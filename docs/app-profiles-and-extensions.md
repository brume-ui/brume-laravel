# 多後台與擴充套件

## 以同一份程式碼啟動不同後台

在主機的 `config/brume.php` 加入下列項目。連線和磁碟名稱需對應主機自己的設定。

```php
'app' => env('BRUME_APP'),
'apps' => [
    'sales' => [
        'connection' => 'sales',
        'name' => '銷售管理',
        'domain' => 'sales.example.test',
        'prefix' => 'admin',
        'disk' => 'sales-assets',
        'temp_disk' => 'sales-temp',
        'extensions' => ['reports' => App\Brume\Reports::class],
    ],
    'support' => [
        'connection' => 'support',
        'disk' => 'support-assets',
        'temp_disk' => 'support-temp',
    ],
],
```

- 分別以 `BRUME_APP=sales`、`BRUME_APP=support` 啟動兩組程序。入口由主機分流。未設定時沿用原設定。未知名稱或缺少連線會中止啟動。
- 每個程序的預設資料庫連線都會改變，包含主機的查詢及 Artisan 指令。請為各後台設定獨立資料庫、上傳磁碟、工作程序、排程、快取檔案及金鑰。使用設定和路由快取時，為每組程序分開指定 `APP_CONFIG_CACHE`、`APP_ROUTES_CACHE`。快取設定已包含後台名稱，改環境變數後要重建。
- 預設使用 `routes/brume-sales.php`、guard `brume_sales`、Cookie `brume_sales_session` 及快取前綴 `brume_sales_`。省略 prefix 時使用後台名稱。可指定 routes、guard、model、role_model、table、username 和 menu。已指定連線的模型要另外檢查其連線設定。
- 逐一確認資料庫目標後執行各後台的遷移。擴充套件狀態存於該連線的 `brume_extensions`。

## 註冊受信任的擴充套件

單一後台可直接使用 `brume.extensions`。多後台各自指定 extensions 清單。以下類別以 `reports` 為設定鍵。

```php
namespace App\Brume;

use Brume\Extensions\Extension;
use Illuminate\Support\Facades\Route;

final class Reports extends Extension
{
    public function version(): int { return 1; }

    public function routes(): void
    {
        Route::get('weekly', [WeeklyController::class, 'index'])
            ->permissionKey('reports_weekly')->label('週報');
    }

    public function menu(): array { return ['reports_weekly' => '週報']; }
    public function up(int $revision): void {}
    public function down(int $revision): void {}
}
```

路由在啟動時註冊。啟用狀態與版本會在每次存取時檢查，並套用登入和權限中介層。路徑為 `/{prefix}/extensions/reports/weekly`。變更路由或清單後請重建路由快取。套件類別在啟用前就會載入，建構子與 routes 應避免寫入資料。

| 指令 | 行為 |
| --- | --- |
| `php artisan brume:extension install reports` | 從第 1 版依序執行 up，初始停用 |
| `php artisan brume:extension enable reports` | 僅可啟用與程式碼版本一致的套件 |
| `php artisan brume:extension menu reports` | 匯入本套件的頁面，重跑會略過既有項目 |
| `php artisan brume:extension disable reports` | 停用路由，隱藏本套件匯入的選單 |
| `php artisan brume:extension update reports` | 依序執行缺少的版本，保留原本啟用狀態 |
| `php artisan brume:extension rollback reports` | 停用後，以仍包含該版 down 的程式碼退回一版 |

多後台請在對應程序的環境執行。up 和 down 應只處理該版的變更。狀態與同一連線的資料寫入使用資料庫交易。外部服務、檔案及會隱含提交的 DDL 無法靠這個交易回復，請分開安排。
