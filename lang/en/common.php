<?php
declare(strict_types=1);

return [
    'app.name' => 'PROCURA',
    'common.save' => 'Save',
    'common.cancel' => 'Cancel',
    'common.back' => 'Back',
    'common.search' => 'Search',
    'common.language' => 'Language',
    'common.error.generic' => 'An error occurred. Please try again or contact an administrator.',
    'common.error.forbidden' => 'You are not allowed to perform this operation.',
    'common.error.not_found' => 'The requested record was not found.',
    'common.error.validation' => 'Please check the entered information.',
    'common.error.csrf' => 'The form has expired. Please refresh the page.',
    'common.saved' => 'Changes have been saved.',
    'common.items' => [
        'one' => '{count} item',
        'other' => '{count} items',
    ],
    'language.sr' => 'Serbian',
    'language.en' => 'English',
    'requisition.error.base_unit_mismatch' => 'The requisition unit must match the product base unit.',
    'products.error.base_unit_locked' => 'The base unit cannot be changed after the product has been used in a requisition or purchase order.',
    'requisition.error.duplicate_demand' => 'An active requisition already exists for this product and location.',
];
