<?php

namespace Wizone\Notifications;

use PHPMailer\PHPMailer\PHPMailer;

abstract class Mailer
{
    protected PHPMailer $mail;

    public function __construct()
    {
        $this->mail = self::initializeMailer();
    }

    /**
     * Initialise et configure une instance PHPMailer
     */
    protected static function initializeMailer(): PHPMailer
    {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = SMTP_INFOS['HOST'];
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_INFOS['USERNAME'];
        $mail->Password = SMTP_INFOS['PASSWORD'];
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';

        return $mail;
    }

    /**
     * Prépare l’email avant l’envoi.
     */
    protected function prepareMail(string $recipientEmail, string $recipientName, string $subject): void
    {
        $this->mail->clearAddresses();
        $this->mail->clearReplyTos();
        $this->mail->setFrom(SMTP_INFOS['USERNAME'], SMTP_INFOS['FROM_NAME'] ?? SITE_CONFIG['NAME']);
        $this->mail->addAddress($recipientEmail, $recipientName);
        $this->mail->Subject = $subject;
        $this->mail->isHTML(true);
    }

    /**
     * Génère le template HTML de base pour tous les emails
     */
    protected function getBaseTemplate(string $title, string $content, string $color = '#5867dd'): string
    {
        return '
            <!DOCTYPE html>
            <html lang="fr">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <meta http-equiv="X-UA-Compatible" content="IE=edge">
                <title>' . htmlspecialchars($title) . ' - ' . htmlspecialchars(SITE_CONFIG['NAME']) . '</title>
            </head>
            <body style="margin:0; padding:0; background-color:#f6f9fc; font-family:\'Segoe UI\', Roboto, Helvetica, Arial, sans-serif;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f6f9fc;">
                    <tr>
                        <td align="center" style="padding:10px 0;">
                            <table role="presentation" width="700" cellpadding="0" cellspacing="0" style="background-color:#ffffff; border-radius:16px; box-shadow:0 4px 12px rgba(0,0,0,0.05); overflow:hidden;">
                                <tr>
                                    <td style="background-color:' . $color . '; padding:30px 40px; text-align:center;">
                                        <img src="' . htmlspecialchars(SITE_CONFIG['LOGO']) . '" alt="' . htmlspecialchars(SITE_CONFIG['NAME']) . '" style="max-width:200px; height:auto; margin-bottom:15px;">
                                        <h1 style="margin:10px 0 0; color:#ffffff; font-size:28px; font-weight:300; letter-spacing:0.5px;">' . htmlspecialchars($title) . '</h1>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:40px;">
                                        ' . $content . '
                                    </td>
                                </tr>
                                <tr>
                                    <td style="background-color:#f8fafc; padding:30px 40px; text-align:center; border-top:1px solid #e9ecef;">
                                        <p style="margin:0 0 15px; color:#6c757d; font-size:14px;">
                                            <strong>' . htmlspecialchars(SITE_CONFIG['NAME']) . '</strong><br>
                                            Votre solution Wi-Fi professionnelle
                                        </p>
                                        <p style="margin:0 0 20px; color:#6c757d; font-size:13px;">
                                            <a href="' . htmlspecialchars(SITE_CONFIG['URL']) . '" style="color:#5867dd; text-decoration:none; margin:0 10px;">Site web</a> | 
                                            <a href="mailto:' . htmlspecialchars(SITE_CONFIG['ADMIN_EMAIL']) . '" style="color:#5867dd; text-decoration:none; margin:0 10px;">Support</a>
                                        </p>
                                        <p style="margin:0; color:#adb5bd; font-size:12px;">
                                            &copy; ' . date('Y') . ' ' . htmlspecialchars(SITE_CONFIG['NAME']) . '. Tous droits réservés.<br>
                                            Cet email a été envoyé automatiquement, merci de ne pas y répondre.
                                        </p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>
            </body>
            </html>';
    }

    /**
     * Envoi final du message préparé.
     */
    protected function sendPreparedMail(): bool
    {
        try {
            return $this->mail->send();
        } catch (\Throwable $e) {
            return false;
        }
    }
}
