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

### 各後台的隔離範圍

| 資料 | 啟用 profile 時的行為 |
| --- | --- |
| 路徑與身分 | 各後台使用自己的路由前綴、guard 和帳號連線。若前綴相同，請使用不同網域並由可信入口選擇後台。 |
| Session | Cookie 名稱包含後台名稱，Path 跟隨路由前綴。檔案型 session 在原目錄下分別使用 `brume-sales`、`brume-support` 子目錄，首次切換後需重新登入。 |
| 快取 | 各後台有獨立鍵前綴。檔案型 cache 和 lock 也各用上述子目錄。若自訂儲存驅動不支援前綴或需要執行全庫清除，請使用獨立儲存服務。 |
| 草稿與檔案 | 草稿和上傳 token 使用表單模型的專用資料庫，保留原有的表單、帳號與記錄識別。請為各後台明確設定不同的 `disk` 和 `temp_disk`，且實際根目錄或儲存空間也必須不同。欄位若另指定磁碟，也須採用獨立位置。 |
| 瀏覽器偏好 | 傳給 renderer 的 `gridId` 和 `formId` 會加上後台名稱，例如 `sales:users`，避免同站的欄位顯示、樹狀收合與儲存後去向互相覆蓋。語系和配色等全站偏好仍可共用。 |

非檔案型 session 請分別配置儲存連線或獨立快取範圍。共用 session 資料表時，僅改 Cookie 名稱無法隔離相同的 session ID。不要讓不同後台共用可寫入的上傳根目錄，即使兩邊的磁碟名稱不同。

### 同一個部署同時提供 /admin 與 /partner

建議做法是不寫任何 PHP 分流程式：每個後台一組 PHP-FPM pool，由 pool 設定 `BRUME_APP`，再讓 nginx 依路徑選 pool。以下以 `admin`、`partner` 兩個 profile 為例，路由前綴分別是 `admin` 和 `partner`。

```ini
; /etc/php/8.4/fpm/pool.d/brume-admin.conf
[brume-admin]
listen = /run/php/brume-admin.sock
env[BRUME_APP] = admin
env[APP_CONFIG_CACHE] = /var/www/app/bootstrap/cache/config-admin.php
env[APP_ROUTES_CACHE] = /var/www/app/bootstrap/cache/routes-admin.php

; /etc/php/8.4/fpm/pool.d/brume-partner.conf
[brume-partner]
listen = /run/php/brume-partner.sock
env[BRUME_APP] = partner
env[APP_CONFIG_CACHE] = /var/www/app/bootstrap/cache/config-partner.php
env[APP_ROUTES_CACHE] = /var/www/app/bootstrap/cache/routes-partner.php
```

```nginx
server {
    server_name example.test;
    root /var/www/app/public;

    location /admin {
        try_files $uri @admin;
    }
    location /partner {
        try_files $uri @partner;
    }
    location @admin {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/brume-admin.sock;
    }
    location @partner {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/brume-partner.sock;
    }
}
```

- 兩個後台用不同網域時，改成兩個 `server` 區塊，各自 `fastcgi_pass` 到自己的 pool。
- 快取要在相同的環境變數下各建一次，例如 `BRUME_APP=admin APP_CONFIG_CACHE=… APP_ROUTES_CACHE=… php artisan config:cache`，再執行 `route:cache`。兩個後台不可共用同一份設定或路由快取檔。
- 佇列和排程也是每個後台各一組程序：`BRUME_APP=admin php artisan queue:work`、`BRUME_APP=admin php artisan schedule:run`，`partner` 同理。Artisan 指令同樣要帶上對應的 `APP_CONFIG_CACHE`。
- 這份範例是設定示意，未納入本套件的自動化測試。路徑、PHP 版本和 socket 位置請依主機調整。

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
| `php artisan brume:extension enable reports` | 僅可啟用與程式碼版本一致的套件，同步匯入選單 |
| `php artisan brume:extension menu reports` | 在已啟用的版本手動重新同步選單，補回遺失項目 |
| `php artisan brume:extension disable reports` | 停用路由，隱藏本套件匯入的選單 |
| `php artisan brume:extension update reports` | 依序執行缺少的版本，保留原本啟用狀態，已啟用時同步選單 |
| `php artisan brume:extension rollback reports` | 停用後，以仍包含該版 down 的程式碼退回一版 |
| `php artisan brume:extension uninstall reports` | 停用後，從已安裝版本依序執行 down 到第 1 版，移除套件管理的選單與安裝紀錄，之後可重新 install |

### 報表套件部署與復原

1. 首次部署先執行 `install`，再執行 `enable`。重複安裝會失敗。無須另執行 `menu`。
2. 升到第 2 版時，部署包含第 1、2 版遷移的程式碼並執行 `update`。資料版本與程式碼版本不一致時，已登入使用者取得 404，選單也會隱藏該頁。
3. 要退回第 1 版，先 `disable`，保留第 2 版程式碼執行一次 `rollback`，再部署第 1 版程式碼並 `enable`。只回滾到第 0 版仍保留安裝紀錄。
4. 完整卸載會執行每一版的反向遷移，請事先備份要保留的資料。先 `disable` 再 `uninstall`，成功後才能移除套件設定及程式碼。若某次 down 失敗，修正原因後可重跑卸載。

`menu()` 的鍵必須對應本套件路徑內可列入選單的頁面。啟用、已啟用時更新和手動同步都會移除不再宣告的自有頁面。系統保留管理員調整的標題與排序。只改標題的項目仍屬套件管理，卸載時也會刪除。管理員自行建立的同目標頁面、已改換類型或目標的項目都保留原資料。即使是自行建立的頁面，只要目標套件無法使用，後台也會隱藏該入口。

要移除的自有頁面若還有子項目，請先移走子項目再重試。選單目標越界、模型事件拒絕建立選單或遷移拋出例外時，同次操作中套件狀態、選單和同一交易的資料寫入都會回滾。

多後台請在對應程序的環境執行。up 和 down 應只處理該版的變更。狀態與同一連線的資料寫入使用資料庫交易。外部服務、檔案及會隱含提交的 DDL 無法靠這個交易回復，請分開安排。

## 循序請求共用 PHP 程序

用 `Brume\Support\ProfileDispatcher` 在 HTTP 入口選擇已核准的應用工廠。工廠每次必須回傳一個尚未啟動的新 Laravel Application。設定檔保留上面的 `brume.apps`，關閉路由快取。

```php
$factory = static fn () => require __DIR__.'/../bootstrap/app.php';
$dispatcher = new \Brume\Support\ProfileDispatcher([
    'sales' => $factory,
    'support' => $factory,
]);
$response = $dispatcher->dispatch($trustedProfile, $request);
```

請從受信任的入口指定 profile。不得直接套用查詢字串或未驗證的 Host。此入口會執行 Kernel 的 handle 與 terminate。並行請求、串流回應或有其他全域狀態的主機，仍請使用獨立程序。

## 實驗性：每個請求一個子程序（ProfileWorker）

`Brume\Support\ProfileWorker` 是由主機自行呼叫的元件，套件本身不會啟用它。它仍屬實驗性質，介面可能調整。正式環境請優先採用上面「每個後台一組程序」的做法。

```php
$pool = new \Brume\Support\ProfileWorker([
    'sales' => base_path('bootstrap/app.php'),
    'support' => base_path('bootstrap/app.php'),
]);
$job = $pool->start($trustedProfile, $request);
$response = $pool->finish($job);
```

對各可信 profile 呼叫 `start()`，可先啟動多個工作，再逐一以 `finish()` 取得回應。支援檔案上傳、下載與串流。子程序不可額外寫入標準輸出。

- PHP 執行檔：在 CLI 下預設使用目前的執行檔（`PHP_BINARY`），其他 SAPI 則從 `PATH` 找 `php`。第二個建構參數可以指定路徑，在 FPM 下建議明確指定。
- 失敗時 `finish()` 或讀取串流內容時會拋出 `RuntimeException`，訊息包含子程序的結束代碼和標準錯誤輸出的最後 4 KB，不含請求內容。這段文字來自子程序，請寫入記錄，不要顯示給使用者。

### 限制

- 每個請求都啟動新的 PHP 程序並完整載入框架，延遲和 CPU 成本明顯高於 FPM。
- 沒有程序池，也沒有並行上限。主機必須自行限制同時啟動的數量。
- 整個請求內容（含 body）會先序列化並緩衝後寫入子程序的標準輸入，不適合大型 body。
- 逾時預設 60 秒，涵蓋整個回應。串流回應若超過時間，會在已送出 200 狀態碼之後中斷。
- 必須在 Cookie 加解密及其他會修改請求的中介層之前呼叫，子程序收到的要是原始請求。
- 上傳檔案沿用父程序的暫存檔。父子程序需共用上傳暫存目錄，並在原請求結束前完成派送。
- 需要 Symfony Process 和 `proc_open`。許多 FPM 環境會用 `disable_functions` 停用 `proc_open`。
- 需停用共用的路由快取。
- 不適用於 Octane。Windows 未經測試。
- 只處理 HTTP 請求。佇列和排程仍需每個後台各自的程序。

## alpha.16

- `brume:make` 支援 `--filters` 和重複的 `--repeater=items:code,stock`。關聯方法需有 HasMany 回傳型別，欄位清單不可包含外鍵或隱藏欄位。
- 資源實作 `Brume\Resource\HasDetail` 並使用 `Brume\Resource\ShowsDetail`，在 `detail(Request $request, Model $record): Page` 指定可見元件。查詢沿用資源範圍。
- `Conditions::gt/gte/lt/lte` 可比較數字。多選欄位的 `when` 可使用 contains、containsAny、containsAll。
- `tree(...)->nodes(...)->dialog()->searchable()` 提供搜尋與確認。用 `remoteTree('/admin/regions')` 可以在首次開啟時從同源網址整批載入。主機端點應執行相同授權並回傳 `$tree->treeOptions()`，儲存時仍以 nodes 宣告的資料驗證。
- 預編譯資產與安裝指令都使用 UI alpha.53。此版本已包含共用元件修正。
- 樹狀選項端點可呼叫 `$tree->searchTree($query, $page, 20)`，按完整根分支分頁，保留父子勾選語意。
- UI alpha.53 起，遠端樹狀選項的請求與其他遠端欄位相同，會帶上 CSRF 與登入憑證；登入逾時時端點回應 JSON 401。唯讀表單會從第 1 頁起逐頁讀取同一端點（第 2 頁起帶 `page`，不帶 `q`），直到每個已選值都有標題或 `hasMore` 為 false，最多 50 頁；超出範圍的頁碼回傳空的 `options` 與 `hasMore: false`。
