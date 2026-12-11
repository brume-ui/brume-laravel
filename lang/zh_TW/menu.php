<?php

return [
    'home' => '首頁',
    'dashboard' => '儀表板',
    'system' => '系統管理',
    'users' => '管理員',
    'roles' => '角色',
    'menu' => '選單',
    'logs' => '操作紀錄',
    'settings' => '設定',
    'import_group_url' => '群組「:title」不能同時有網址，已略過它的網址。',
    'import_invalid' => '選單設定中有一個項目不是陣列（:type），已略過。',
    'import_failed' => '匯入選單失敗（:message），請修正後執行 php artisan brume:menu-import。',
    'append_failed' => '無法把內建頁面加入選單（:message），請到「系統管理 → 選單」手動新增。',
    'import_nested' => '「:title」位於第三層，選單只顯示兩層，已略過。',
    'import_refused' => '選單資料表已有資料，請加上 --force 覆蓋。',
    'imported' => '已匯入 :count 個選單項目。',
];
