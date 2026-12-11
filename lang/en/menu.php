<?php

return [
    'home' => 'Home',
    'dashboard' => 'Dashboard',
    'system' => 'System',
    'users' => 'Admins',
    'roles' => 'Roles',
    'menu' => 'Menu',
    'logs' => 'Operation log',
    'settings' => 'Settings',
    'import_group_url' => 'Group ":title" cannot have a url as well; its url was dropped.',
    'import_invalid' => 'A menu config entry is not an array (:type); it was skipped.',
    'import_failed' => 'Importing the menu failed (:message); fix it and run php artisan brume:menu-import.',
    'append_failed' => 'Could not add the built-in pages to the menu (:message); add them in System → Menu.',
    'import_nested' => '":title" is on the third level; the menu shows two levels, so it was skipped.',
    'import_refused' => 'The menu table already has rows; add --force to replace them.',
    'imported' => 'Imported :count menu items.',
];
