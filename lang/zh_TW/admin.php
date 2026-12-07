<?php

// The built-in 管理員 and 角色 pages (Brume\Admin).
return [
    'users' => [
        'name' => '管理員',
        'username' => '帳號',
        'display_name' => '名稱',
        'avatar' => '頭像',
        'password' => '密碼',
        'roles' => '角色',
        'roles_help' => '只能指派權限全部都是你也有的角色。',
        'is_super' => '超級管理員',
        'status' => '狀態',
        'enabled' => '啟用',
        'disabled' => '停用',
        'yes' => '是',
        'no' => '否',
        'created_at' => '建立時間',
        'search' => '搜尋帳號或名稱',
        'disable' => [
            'label' => '停用',
            'confirm' => '停用這位管理員？',
            'description' => '停用後無法登入，已登入的畫面會在下一個動作時登出。',
            'done' => '已停用「:name」',
        ],
        'enable' => [
            'label' => '啟用',
            'confirm' => '啟用這位管理員？',
            'done' => '已啟用「:name」',
        ],
        'errors' => [
            'disable_self' => '不能停用自己。',
            'unsuper_self' => '不能取消自己的超級管理員。',
            'last_super' => '系統裡至少要有一位啟用中的超級管理員。',
        ],
    ],
    'roles' => [
        'name' => '角色',
        'role_name' => '名稱',
        'slug' => '代碼',
        'slug_help' => '小寫英文字母、數字、底線或連字號，例如 customer-service。',
        'members' => '人數',
        'permissions_count' => '權限數',
        'permissions' => '權限',
        'delete' => [
            'confirm' => '刪除這個角色？',
            'in_use' => '目前有 :count 位管理員使用這個角色，刪除後他們會失去這個角色的權限。',
            'unused' => '目前沒有管理員使用這個角色。刪除後無法復原。',
            'batch_confirm' => '刪除所選的 {count} 個角色？',
            'batch_description' => '使用中的角色也會刪除，使用它們的管理員會失去這些角色的權限。',
        ],
    ],
];
