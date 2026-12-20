<?php

return [
    'invalid_name' => '名称“:name”不合法，请使用英文字母，例如 Order 或 Shop/Order。',
    'no_model' => '找不到 model :model，请用 --model 指定 Eloquent model 的完整类名。',
    'no_table' => '数据表 :table（:model）不存在，请先执行 migration。',
    'exists' => ':path 已存在。请用 --diff 查看差异，--force 只能覆盖控制器。',
    'created' => '已创建 :path。',
    'route_added' => '已在 :path 加上：:line',
    'route_exists' => ':path 已经有 :class 或网址 :uri 的路由，没有再加。',
    'route_manual' => '无法自动修改 :path，请自行加上：:lines',
    'no_routes' => '找不到 :path，请自行加上路由：:lines',
    'next_menu' => '到“系统管理 → 菜单”把新页面加入菜单；权限会自动出现在“角色”。',
    'next_review' => '生成的字段是根据数据表推测的，请检查字段类型、必填和标签。',
    'todo_json' => '这是 JSON 字段：请换成 keyValue、list 或 repeater 等字段再启用（直接用 textarea 会把数据存成字符串）；字段不可为 null 时，启用前新增会失败。',
    'todo_password' => '密码字段不能为空：新增时一定要填密码，或让数据表的 password 字段可以为 null。',
    'yes' => '是',
    'no' => '否',
];
