<?php

namespace Vinted\Utils\Module;

class ArbreUtils
{
    /**
     * Transforme une liste plate d'éléments (ayant `id` et `parent_id`) en arbre hiérarchique.
     *
     * Préserve l'ordre initial des éléments à chaque niveau. Les éléments dont le parent
     * est absent de la liste (ex. parent désactivé dans une vue publique) ne sont pas inclus.
     *
     * @param array<int, array<string, mixed>> $elements   Liste plate triée.
     * @param string                           $cleEnfants Nom de la clé contenant les enfants.
     * @return array<int, array<string, mixed>>
     */
    public static function construire(array $elements, string $cleEnfants = 'sous_categories'): array
    {
        $noeuds = [];
        foreach ($elements as $element) {
            $id = (string) $element['id'];
            $element[$cleEnfants] = [];
            $noeuds[$id] = $element;
        }

        $arbre = [];
        foreach ($noeuds as $id => &$noeud) {
            $parentId = $noeud['parent_id'] ?? null;
            if ($parentId === null || $parentId === '') {
                $arbre[] = &$noeud;
            } elseif (isset($noeuds[$parentId])) {
                $noeuds[$parentId][$cleEnfants][] = &$noeud;
            }
        }
        unset($noeud);

        return $arbre;
    }
}
