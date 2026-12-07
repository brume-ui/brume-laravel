<?php

// The built-in 管理员 and 角色 pages (Brume\Admin).
return [
    'users' => [
        'name' => '管理员',
        'username' => '账号',
        'display_name' => '名称',
        'avatar' => '头像',
        'password' => '密码',
        'roles' => '角色',
        'roles_help' => '只能指派权限全部都是你也有的角色。',
        'is_super' => '超级管理员',
        'status' => '状态',
        'enabled' => '启用',
        'disabled' => '停用',
        'yes' => '是',
        'no' => '否',
        'created_at' => '创建时间',
        'search' => '搜索账号或名称',
        'disable' => [
            'label' => '停用',
            'confirm' => '停用这位管理员？',
            'description' => '停用后无法登录，已登录的页面会在下一个操作时登出。',
            'done' => '已停用“:name”',
        ],
        'enable' => [
            'label' => '启用',
            'confirm' => '启用这位管理员？',
            'done' => '已启用“:name”',
        ],
        'errors' => [
            'disable_self' => '不能停用自己。',
            'unsuper_self' => '不能取消自己的超级管理员。',
            'last_super' => '系统里至少要有一位启用中的超级管理员。',
        ],
    ],
    'roles' => [
        'name' => '角色',
        'role_name' => '名称',
        'slug' => '代码',
        'slug_help' => '小写英文字母、数字、下划线或连字符，例如 customer-service。',
        'members' => '人数',
        'permissions_count' => '权限数',
        'permissions' => '权限',
        'delete' => [
            'confirm' => '删除这个角色？',
            'in_use' => '目前有 :count 位管理员使用这个角色，删除后他们会失去这个角色的权限。',
            'unused' => '目前没有管理员使用这个角色。删除后无法恢复。',
            'batch_confirm' => '删除所选的 {count} 个角色？',
            'batch_description' => '使用中的角色也会删除，使用它们的管理员会失去这些角色的权限。',
        ],
    ],
];
