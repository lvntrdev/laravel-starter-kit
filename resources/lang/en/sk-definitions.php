<?php

return [
    'title' => 'Definitions',
    'subtitle' => 'Lists used by forms, filters and tables: departments, tags, cancel reasons and so on.',
    'entity' => 'Entry',
    'dictionary' => 'List',
    'add_entry' => 'Add entry',
    'edit_entry' => 'Edit entry',
    'new_dictionary' => 'New list',
    'system' => 'System',
    'system_hint' => 'The application relies on this list. You can change labels, colors and icons; entries cannot be added, removed or reordered.',
    'inactive' => 'Inactive',
    'empty' => 'No lists yet.',
    'load_error' => 'The lists could not be loaded.',
    'move_up' => 'Move :name up',
    'move_down' => 'Move :name down',
    'delete_confirm' => '":name" will be deleted. Records that already use it will no longer show its label.',

    'fields' => [
        'key' => 'List key',
        'key_hint' => 'Used in code, for example department. Cannot be changed later.',
        'value' => 'Value',
        'value_hint' => 'Stored on records, for example sales. Cannot be changed later.',
        'label' => 'Label',
        'severity' => 'Color',
        'severity_none' => 'None',
        'icon' => 'Icon',
        'icon_hint' => 'Icon class, for example pi pi-tag',
        'is_active' => 'Active',
        'is_active_hint' => 'An inactive entry disappears from every list. Records that already use it no longer show its label.',
    ],

    'errors' => [
        'system_locked' => 'The application relies on this list, so its entries cannot be added, removed or reordered.',
        'value_exists' => 'This value already exists in the list.',
        'order_stale' => 'The list changed in the meantime. Reload it and try again.',
        'key_format' => 'The key starts with a letter and contains only letters, digits, hyphens and underscores.',
        'value_format' => 'The value contains only letters without accents, digits, dots, hyphens and underscores.',
    ],
];
