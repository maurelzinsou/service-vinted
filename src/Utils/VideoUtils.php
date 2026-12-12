<?php

namespace Vinted\Utils;

use finfo;
use getID3;
use InvalidArgumentException;

class VideoUtils
{
    /**
     * Analyse un fichier MP4 local via getID3 et valide sa signature, son poids,
     * sa durée et son format vertical (hauteur > largeur).
     *
     * @return array{
     *     mime: string,
     *     duree_secondes: int,
     *     poids: int,
     *     largeur: int,
     *     hauteur: int
     * }
     */
    public static function analyserEtValiderMp4(
        string $filePath,
        int $poidsMaxOctets,
        int $dureeMaxSecondes
    ): array {
        if (!is_file($filePath)) {
            throw new InvalidArgumentException('Fichier vidéo introuvable.', 422);
        }

        $poids = (int) filesize($filePath);
        if ($poids <= 0) {
            throw new InvalidArgumentException('Le fichier vidéo est vide.', 422);
        }

        if ($poids > $poidsMaxOctets) {
            throw new InvalidArgumentException(
                sprintf('Le poids réel de la vidéo dépasse la limite autorisée (%.1f Mo).', $poidsMaxOctets / 1_048_576),
                422
            );
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = (string) $finfo->file($filePath);
        if (!in_array($mime, ['video/mp4', 'video/quicktime', 'application/octet-stream'], true)) {
            throw new InvalidArgumentException('Signature invalide : seul le format MP4 (video/mp4) est accepté.', 422);
        }

        $handle = fopen($filePath, 'rb');
        $header = $handle !== false ? fread($handle, 12) : false;
        if ($handle !== false) {
            fclose($handle);
        }

        if (!is_string($header) || strlen($header) < 12 || substr($header, 4, 4) !== 'ftyp') {
            if (is_string($header) && str_starts_with($header, '--')) {
                throw new InvalidArgumentException(
                    'Le fichier reçu sur R2 est encapsulé en multipart/form-data. L\'envoi PUT doit se faire en binaire brut (Body -> binary).',
                    422
                );
            }

            throw new InvalidArgumentException('Signature MP4 invalide (en-tête ftyp absent).', 422);
        }

        $getID3 = new getID3();
        $info   = $getID3->analyze($filePath);

        $errors = array_values(array_filter(
            is_array($info['error'] ?? null) ? $info['error'] : [],
            fn (mixed $err): bool => !str_contains(strtolower((string) $err), 'fragmented mp4')
        ));

        if ($errors !== []) {
            throw new InvalidArgumentException('Fichier MP4 corrompu ou illisible.', 422);
        }

        $fileFormat = (string) ($info['fileformat'] ?? '');
        if (!in_array($fileFormat, ['mp4', 'quicktime'], true) || empty($info['video'])) {
            throw new InvalidArgumentException('Conteneur vidéo invalide : format MP4 requis.', 422);
        }

        $dureeFloat = (float) ($info['playtime_seconds'] ?? 0);
        $largeur    = (int) ($info['video']['resolution_x'] ?? 0);
        $hauteur    = (int) ($info['video']['resolution_y'] ?? 0);

        if ($dureeFloat <= 0 || $largeur <= 0 || $hauteur <= 0) {
            $fallback = self::extractIsoBmffMetrics($filePath);
            if ($dureeFloat <= 0 && $fallback['duree'] > 0) {
                $dureeFloat = $fallback['duree'];
            }
            if ($largeur <= 0 && $fallback['largeur'] > 0) {
                $largeur = $fallback['largeur'];
            }
            if ($hauteur <= 0 && $fallback['hauteur'] > 0) {
                $hauteur = $fallback['hauteur'];
            }
        }

        if ($dureeFloat <= 0) {
            throw new InvalidArgumentException('Impossible de déterminer la durée de la vidéo.', 422);
        }

        $duree = (int) ceil($dureeFloat);
        if ($duree > $dureeMaxSecondes) {
            throw new InvalidArgumentException(
                "La durée de la vidéo ({$duree}s) dépasse le maximum autorisé ({$dureeMaxSecondes}s).",
                422
            );
        }

        if ($largeur <= 0 || $hauteur <= 0) {
            throw new InvalidArgumentException('Impossible de déterminer les dimensions de la vidéo.', 422);
        }

        if ($hauteur <= $largeur) {
            throw new InvalidArgumentException(
                "Format vertical obligatoire : la hauteur ({$hauteur}px) doit être supérieure à la largeur ({$largeur}px).",
                422
            );
        }

        return [
            'mime'           => 'video/mp4',
            'duree_secondes' => $duree,
            'poids'          => $poids,
            'largeur'        => $largeur,
            'hauteur'        => $hauteur,
        ];
    }

    /**
     * Extrait la durée et les dimensions depuis les atomes ISO BMFF (utile pour les MP4 fragmentés).
     *
     * @return array{duree: float, largeur: int, hauteur: int}
     */
    public static function extractIsoBmffMetrics(string $filePath): array
    {
        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            return ['duree' => 0.0, 'largeur' => 0, 'hauteur' => 0];
        }

        $fileSize = (int) filesize($filePath);
        $state = [
            'mvhd_timescale'     => 0,
            'mvhd_duration'      => 0,
            'mehd_duration'      => 0,
            'largeur'            => 0,
            'hauteur'            => 0,
            'video_timescale'    => 0,
            'default_dur_by_id'  => [],
            'moof_duration'      => 0.0,
        ];

        try {
            self::scanBoxes($handle, 0, $fileSize, $state);
        } finally {
            fclose($handle);
        }

        $duree = 0.0;
        if ($state['mvhd_timescale'] > 0 && $state['mehd_duration'] > 0) {
            $duree = $state['mehd_duration'] / $state['mvhd_timescale'];
        } elseif ($state['mvhd_timescale'] > 0 && $state['mvhd_duration'] > 0) {
            $duree = $state['mvhd_duration'] / $state['mvhd_timescale'];
        } elseif ($state['moof_duration'] > 0) {
            $duree = $state['moof_duration'];
        }

        return [
            'duree'   => $duree,
            'largeur' => $state['largeur'],
            'hauteur' => $state['hauteur'],
        ];
    }

    /**
     * @param resource             $handle
     * @param array<string, mixed> $state
     */
    private static function scanBoxes($handle, int $start, int $end, array &$state): void
    {
        $containers = ['moov', 'trak', 'mdia', 'mvex', 'moof', 'traf'];
        $offset = $start;

        while ($offset + 8 <= $end) {
            fseek($handle, $offset);
            $hdr = fread($handle, 8);
            if (!is_string($hdr) || strlen($hdr) < 8) {
                break;
            }

            $size = unpack('Nsize', substr($hdr, 0, 4))['size'];
            $type = substr($hdr, 4, 4);
            $headerLen = 8;

            if ($size === 1) {
                $ext = fread($handle, 8);
                if (!is_string($ext) || strlen($ext) < 8) {
                    break;
                }
                $size = unpack('Jsize', $ext)['size'];
                $headerLen = 16;
            } elseif ($size === 0) {
                $size = $end - $offset;
            }

            if ($size < $headerLen || $offset + $size > $end) {
                break;
            }

            $payloadStart = $offset + $headerLen;
            $payloadLen   = $size - $headerLen;

            if (in_array($type, $containers, true)) {
                self::scanBoxes($handle, $payloadStart, $offset + $size, $state);
            } elseif ($type === 'mvhd' && $payloadLen >= 20) {
                $buf = fread($handle, min($payloadLen, 36));
                if (is_string($buf) && strlen($buf) >= 20) {
                    $version = ord($buf[0]);
                    if ($version === 1 && strlen($buf) >= 32) {
                        $state['mvhd_timescale'] = unpack('N', substr($buf, 20, 4))[1];
                        $state['mvhd_duration']  = unpack('J', substr($buf, 24, 8))[1];
                    } else {
                        $state['mvhd_timescale'] = unpack('N', substr($buf, 12, 4))[1];
                        $state['mvhd_duration']  = unpack('N', substr($buf, 16, 4))[1];
                    }
                }
            } elseif ($type === 'mehd' && $payloadLen >= 8) {
                $buf = fread($handle, min($payloadLen, 16));
                if (is_string($buf) && strlen($buf) >= 8) {
                    $version = ord($buf[0]);
                    $state['mehd_duration'] = ($version === 1 && strlen($buf) >= 12)
                        ? unpack('J', substr($buf, 4, 8))[1]
                        : unpack('N', substr($buf, 4, 4))[1];
                }
            } elseif ($type === 'tkhd' && $payloadLen >= 84) {
                $buf = fread($handle, min($payloadLen, 96));
                if (is_string($buf) && strlen($buf) >= 84) {
                    $version = ord($buf[0]);
                    $dimOffset = $version === 1 ? 88 : 76;
                    if (strlen($buf) >= $dimOffset + 8) {
                        $w = unpack('N', substr($buf, $dimOffset, 4))[1] >> 16;
                        $h = unpack('N', substr($buf, $dimOffset + 4, 4))[1] >> 16;
                        if ($w > 0 && $h > 0) {
                            $state['largeur'] = $w;
                            $state['hauteur'] = $h;
                        }
                    }
                }
            } elseif ($type === 'mdhd' && $payloadLen >= 20) {
                $buf = fread($handle, min($payloadLen, 28));
                if (is_string($buf) && strlen($buf) >= 20) {
                    $version = ord($buf[0]);
                    $ts = $version === 1 && strlen($buf) >= 24
                        ? unpack('N', substr($buf, 20, 4))[1]
                        : unpack('N', substr($buf, 12, 4))[1];
                    if ($ts > 0) {
                        $state['last_mdhd_timescale'] = $ts;
                    }
                }
            } elseif ($type === 'hdlr' && $payloadLen >= 12) {
                $buf = fread($handle, 12);
                if (is_string($buf) && strlen($buf) === 12 && substr($buf, 8, 4) === 'vide' && !empty($state['last_mdhd_timescale'])) {
                    $state['video_timescale'] = $state['last_mdhd_timescale'];
                }
            } elseif ($type === 'trex' && $payloadLen >= 24) {
                $buf = fread($handle, 24);
                if (is_string($buf) && strlen($buf) === 24) {
                    $trackId = unpack('N', substr($buf, 4, 4))[1];
                    $defDur  = unpack('N', substr($buf, 12, 4))[1];
                    $state['default_dur_by_id'][$trackId] = $defDur;
                }
            } elseif ($type === 'tfhd' && $payloadLen >= 8) {
                $buf = fread($handle, min($payloadLen, 32));
                if (is_string($buf) && strlen($buf) >= 8) {
                    $flags   = unpack('N', "\x00" . substr($buf, 1, 3))[1];
                    $trackId = unpack('N', substr($buf, 4, 4))[1];
                    $pos     = 8;
                    if (($flags & 0x01) !== 0) { $pos += 8; } // base-data-offset
                    if (($flags & 0x02) !== 0) { $pos += 4; } // sample-description-index
                    $defDur = $state['default_dur_by_id'][$trackId] ?? 0;
                    if (($flags & 0x08) !== 0 && strlen($buf) >= $pos + 4) {
                        $defDur = unpack('N', substr($buf, $pos, 4))[1];
                    }
                    $state['current_traf_dur'] = $defDur;
                }
            } elseif ($type === 'trun' && $payloadLen >= 8 && ($state['video_timescale'] ?? 0) > 0) {
                $buf = fread($handle, min($payloadLen, 131072));
                if (is_string($buf) && strlen($buf) >= 8) {
                    $flags = unpack('N', "\x00" . substr($buf, 1, 3))[1];
                    $count = unpack('N', substr($buf, 4, 4))[1];
                    $pos   = 8;
                    if (($flags & 0x01) !== 0) { $pos += 4; }
                    if (($flags & 0x04) !== 0) { $pos += 4; }

                    $hasDur  = ($flags & 0x100) !== 0;
                    $hasSize = ($flags & 0x200) !== 0;
                    $hasFlgs = ($flags & 0x400) !== 0;
                    $hasCto  = ($flags & 0x800) !== 0;
                    $entrySz = ($hasDur ? 4 : 0) + ($hasSize ? 4 : 0) + ($hasFlgs ? 4 : 0) + ($hasCto ? 4 : 0);

                    if (!$hasDur) {
                        $ticks = $count * ($state['current_traf_dur'] ?? 0);
                        $state['moof_duration'] += $ticks / $state['video_timescale'];
                    } elseif ($entrySz > 0) {
                        $ticks = 0;
                        for ($i = 0; $i < $count && $pos + $entrySz <= strlen($buf); $i++) {
                            $ticks += unpack('N', substr($buf, $pos, 4))[1];
                            $pos   += $entrySz;
                        }
                        $state['moof_duration'] += $ticks / $state['video_timescale'];
                    }
                }
            }

            $offset += $size;
        }
    }
}
