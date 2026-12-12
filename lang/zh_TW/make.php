<?php

return [
    'invalid_name' => '名稱「:name」不合法，請用英文字母，例如 Order 或 Shop/Order。',
    'no_model' => '找不到 model :model，請用 --model 指定 Eloquent model 的完整類別名稱。',
    'no_table' => '資料表 :table（:model）不存在，請先執行 migration。',
    'exists' => ':path 已經存在，加上 --force 才會覆蓋。',
    'created' => '已建立 :path。',
    'route_added' => '已在 routes/brume.php 加上：:line',
    'route_exists' => 'routes/brume.php 已經用到 :class，沒有再加路由。',
    'no_routes' => '找不到 :path，請自行加上路由：:use :line',
    'next_menu' => '到「系統管理 → 選單」把新頁面加進選單；權限會自動出現在「角色」。',
    'next_review' => '產生的欄位是依資料表猜的，請檢查欄位型態、必填和標籤。',
    'todo_json' => '這是 JSON 欄位，請改成 keyValue、list 或 repeater 等合適的欄位。',
    'yes' => '是',
    'no' => '否',
];
