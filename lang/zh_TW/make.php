<?php

return [
    'invalid_name' => '名稱「:name」不合法，請用英文字母，例如 Order 或 Shop/Order。',
    'no_model' => '找不到 model :model，請用 --model 指定 Eloquent model 的完整類別名稱。',
    'no_table' => '資料表 :table（:model）不存在，請先執行 migration。',
    'exists' => ':path 已存在。請用 --diff 查看差異，--force 只能覆蓋控制器。',
    'created' => '已建立 :path。',
    'route_added' => '已在 :path 加上：:line',
    'route_exists' => ':path 已經有 :class 或網址 :uri 的路由，沒有再加。',
    'route_manual' => '無法自動修改 :path，請自行加上：:lines',
    'no_routes' => '找不到 :path，請自行加上路由：:lines',
    'next_menu' => '到「系統管理 → 選單」把新頁面加進選單；權限會自動出現在「角色」。',
    'next_review' => '產生的欄位是依資料表猜的，請檢查欄位型態、必填和標籤。',
    'todo_json' => '這是 JSON 欄位：請換成 keyValue、list 或 repeater 等欄位再啟用（直接用 textarea 會把資料存成字串）；欄位不可為 null 時，啟用前新增會失敗。',
    'todo_password' => '密碼欄位不能是空的：新增時一定要填密碼，或讓資料表的 password 欄位可以是 null。',
    'yes' => '是',
    'no' => '否',
];
