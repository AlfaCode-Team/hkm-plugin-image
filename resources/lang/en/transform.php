<?php

declare(strict_types=1);

/**
 * Messages of the signed image-derivative endpoint (`/img/{path}`).
 * Keep the keys identical to lang/fr/transform.php: a missing key does not
 * fail, it shows English in the middle of a French response.
 */
return [
    'invalid'   => 'The image options are not valid.',
    'dimension' => ':key must be a whole number from 1 to :max.',
    'quality'   => 'q must be a whole number from 1 to 100.',
    'fit'       => 'fit must be one of: :allowed.',
    'fmt'       => 'fmt must be one of: :allowed.',
    'v'         => 'v must be at most 64 characters of letters, digits, ".", "_" or "-".',
    'scalar'    => ':key must be a single value.',
];
