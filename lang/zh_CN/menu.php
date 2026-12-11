<?php

return [
    'home' => '首页',
    'dashboard' => '仪表板',
    'system' => '系统管理',
    'users' => '管理员',
    'roles' => '角色',
    'menu' => '菜单',
    'logs' => '操作记录',
    'settings' => '设置',
    'import_group_url' => '分组“:title”不能同时有网址，已略过它的网址。',
    'import_invalid' => '菜单配置中有一个项目不是数组（:type），已略过。',
    'import_failed' => '导入菜单失败（:message），请修正后执行 php artisan brume:menu-import。',
    'append_failed' => '无法把内置页面加入菜单（:message），请到「系统管理 → 菜单」手动新增。',
    'import_nested' => '“:title”位于第三层，菜单只显示两层，已略过。',
    'import_refused' => '菜单数据表已有数据，请加上 --force 覆盖。',
    'imported' => '已导入 :count 个菜单项目。',
];
