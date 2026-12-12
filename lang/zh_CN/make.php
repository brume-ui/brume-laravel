<?php

return [
    'invalid_name' => '名称“:name”不合法，请使用英文字母，例如 Order 或 Shop/Order。',
    'no_model' => '找不到 model :model，请用 --model 指定 Eloquent model 的完整类名。',
    'no_table' => '数据表 :table（:model）不存在，请先执行 migration。',
    'exists' => ':path 已经存在，加上 --force 才会覆盖。',
    'created' => '已创建 :path。',
    'route_added' => '已在 routes/brume.php 加上：:line',
    'route_exists' => 'routes/brume.php 已经用到 :class，没有再加路由。',
    'no_routes' => '找不到 :path，请自行加上路由：:use :line',
    'next_menu' => '到“系统管理 → 菜单”把新页面加入菜单；权限会自动出现在“角色”。',
    'next_review' => '生成的字段是根据数据表推测的，请检查字段类型、必填和标签。',
    'todo_json' => '这是 JSON 字段，请改成 keyValue、list 或 repeater 等合适的字段。',
    'yes' => '是',
    'no' => '否',
];
