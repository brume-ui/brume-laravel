<?php

// The built-in Admins and Roles pages (Brume\Admin).
return [
    'users' => [
        'name' => 'Admin',
        'username' => 'Username',
        'display_name' => 'Name',
        'avatar' => 'Avatar',
        'password' => 'Password',
        'roles' => 'Roles',
        'roles_help' => 'You can only assign roles whose permissions you all have.',
        'is_super' => 'Super admin',
        'status' => 'Status',
        'enabled' => 'Active',
        'disabled' => 'Disabled',
        'yes' => 'Yes',
        'no' => 'No',
        'created_at' => 'Created',
        'search' => 'Search username or name',
        'disable' => [
            'label' => 'Disable',
            'confirm' => 'Disable this admin?',
            'description' => 'They can no longer sign in; an open session is signed out on its next action.',
            'done' => 'Disabled “:name”',
        ],
        'enable' => [
            'label' => 'Enable',
            'confirm' => 'Enable this admin?',
            'done' => 'Enabled “:name”',
        ],
        'errors' => [
            'disable_self' => 'You cannot disable yourself.',
            'unsuper_self' => 'You cannot remove your own super admin status.',
            'last_super' => 'At least one active super admin must remain.',
        ],
    ],
    'roles' => [
        'name' => 'Role',
        'role_name' => 'Name',
        'slug' => 'Slug',
        'slug_help' => 'Lowercase letters, digits, underscores or hyphens, e.g. customer-service.',
        'members' => 'Members',
        'permissions_count' => 'Permissions',
        'permissions' => 'Permissions',
        'delete' => [
            'confirm' => 'Delete this role?',
            'in_use' => ':count admin(s) have this role and will lose its permissions.',
            'unused' => 'No admin has this role. This cannot be undone.',
            'batch_confirm' => 'Delete the {count} selected roles?',
            'batch_description' => 'Roles in use are deleted too; their admins lose those permissions.',
        ],
    ],
];
