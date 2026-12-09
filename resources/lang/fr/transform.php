<?php

declare(strict_types=1);

/**
 * Messages du point d'accès signé des dérivés d'image (`/img/{path}`).
 * Les clés doivent rester identiques à lang/en/transform.php : une clé
 * manquante n'échoue pas, elle affiche l'anglais au milieu d'une réponse
 * française.
 */
return [
    'invalid'   => 'Les options de l\'image ne sont pas valides.',
    'dimension' => ':key doit être un nombre entier de 1 à :max.',
    'quality'   => 'q doit être un nombre entier de 1 à 100.',
    'fit'       => 'fit doit être l\'une des valeurs : :allowed.',
    'fmt'       => 'fmt doit être l\'une des valeurs : :allowed.',
    'v'         => 'v accepte au plus 64 caractères : lettres, chiffres, « . », « _ » ou « - ».',
    'scalar'    => ':key doit être une valeur unique.',
];
