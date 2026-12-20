# brume/laravel

Brume admin panel for Laravel (Inertia + React). Local candidate [`v0.1.0-alpha.19`](CHANGELOG.md).

## Quick start

Requirements: PHP 8.3+, Laravel 12 or 13. The frontend packages (`@brume-ui/brume-*`) are public
on npmjs.com, so no registry token or `.npmrc` entry is needed.

### 1. Install the package

Extract the local candidate archive next to your application. From the application
directory, register the extracted directory with Composer. The version mapping
works without a VCS checkout or tag. Set the path to match your local layout.

    composer config --json repositories.brume '{"type":"path","url":"../brume-laravel","options":{"symlink":false,"versions":{"brume/laravel":"0.1.0-alpha.19"}}}'
    composer require "brume/laravel:0.1.0-alpha.19"

### 2. Run the installer: pick a frontend mode

**Precompiled (default).** Brume ships a built frontend; no Node toolchain in your project:

    php artisan brume:install

**`--frontend`.** Your project compiles Brume's frontend with its own Vite build (a separate
`vite.brume.config.ts`), so you can register your own React components:

    php artisan brume:install --frontend                  # Laravel 13
    php artisan brume:install --frontend --upgrade-deps   # Laravel 12
    pnpm install            # or npm install
    pnpm brume:dev          # dev server; run pnpm brume:build before deploying

Laravel 12's skeleton pins vite 7 and laravel-vite-plugin 2; Brume's toolchain needs vite 8, so
`--upgrade-deps` raises those versions in `package.json` (it keeps your `^`/`~` and never
downgrades). Without it the installer finishes the rest of the setup, then lists the conflicts and exits with a failure status.

Both modes publish `config/brume.php` and `routes/brume.php`, run the migrations and create the
first admin (it asks, or pass `--username=` and `--password=`, 8+ characters). Other options:

- `--precompiled` switches a `--frontend` project back to the precompiled frontend.
- `--force` overwrites existing frontend files and skips the switch-back question.

Sign in at `/admin` (the prefix is `brume.route.prefix` in `config/brume.php`). In precompiled
mode, re-publish the assets after every `composer update brume/laravel`:

    php artisan vendor:publish --tag=brume-assets --force

### 3. Add a page

Admin routes go in `routes/brume.php` (the file `brume.routes.host` points to). Brume loads it
inside its own route group, so every route already has the `/admin` prefix, the middleware from
`config/brume.php` and requires a signed-in admin. A list is a controller that returns a `Grid`,
registered with `Route::brumeGrid`:

```php
// routes/brume.php
use App\Http\Controllers\Admin\OrderController;
use Illuminate\Support\Facades\Route;

Route::brumeGrid('orders', OrderController::class)->name('brume.orders.index');
```

```php
// app/Http/Controllers/Admin/OrderController.php
namespace App\Http\Controllers\Admin;

use App\Models\Order;
use Brume\Grid\Grid;

class OrderController
{
    public function __invoke(): Grid
    {
        $grid = Grid::make(Order::class)->title('訂單');

        $grid->column('number', '訂單編號');
        $grid->column('total', '金額')->numeric();
        $grid->column('created_at', '建立時間')
            ->display(fn ($value) => $value?->format('Y-m-d H:i'));

        return $grid->perPage(20);
    }
}
```

`Route::brumeGrid('orders', ...)` registers the list page (`GET orders`) plus the endpoints under
`orders/_brume/` that actions, inline editing, the export and remote filter options talk to. See
[Grid](#grid) for what a list can do. A page that only shows rows (no actions, editing, export or
remote filters) also works on a plain `Route::get`.

Paging (`?page=`) is handled for you. To show the page in the sidebar, add it to `menu` in
`config/brume.php` (`url` is relative to the prefix). The config is only the first seed: once
`php artisan migrate` has imported it, the menu is edited in the admin under 系統管理 → 選單
(see [Menu](#menu)):

```php
'menu' => [
    ['title' => 'brume::menu.dashboard', 'icon' => 'layout-dashboard', 'url' => '/'],
    ['title' => '訂單', 'icon' => 'receipt', 'url' => '/orders'],
],
```

Icons are [Lucide](https://lucide.dev/icons) names. An item with `children` (each with `title`
and `url`) becomes a collapsible group.

#### Generate a resource from an existing table (`brume:make`)

When the model and its table already exist (for example a page you are moving over from Dcat),
let Brume write the first version of a list-and-form resource:

```bash
php artisan brume:make Order                          # model App\Models\Order
php artisan brume:make Shop/Order --model='App\Models\ShopOrder' --title=訂單
```

It writes `app/Http/Controllers/Admin/OrderController.php` (a `Shop/` prefix becomes a sub-folder and
namespace) and appends `Route::brumeResource('orders', OrderController::class);` with its `use` lines
to `routes/brume.php`. The page then shows up in the menu editor's page list, and its permission
under 角色. Options:

- `--model=` any Eloquent model; the default is `App\Models\<Name>`.
- `--title=` the page name; the default is the table comment, else the model name (`Shop Order`).
- `--force` allows replacing a controller with different contents. Identical files are skipped.
- `--no-route` leaves `routes/brume.php` alone. Nothing is added either when the routes file already
  routes the class or the URI, ends with `?>`, or would not parse afterwards; the command then prints the
  lines to add. An existing `Route` facade import (also inside a `{...}` group) is reused, and the full
  class name is written when another class already has the controller's short name.

#### Preview and optional scaffold files

For an existing `suppliers` table with an auto-incrementing `id` and a `title` column:

```bash
php artisan brume:make Supplier --make-model --table=suppliers --show --lang=zh_TW --seed --action --preview
php artisan brume:make Supplier --make-model --table=suppliers --show --lang=zh_TW --seed --action --diff
php artisan brume:make Supplier --make-model --table=suppliers --show --lang=zh_TW --seed --action
```

`--preview` prints proposed source. `--diff` prints removed and added lines for the changed
span of each file. Both inspect the existing table and leave the project untouched.
Use the last command only after reviewing the plan. No database migrations or seed data
are applied by the generator.

| Option | Output in the example |
| --- | --- |
| Default | `app/Http/Controllers/Admin/SupplierController.php`, plus one route in an existing `routes/brume.php` unless `--no-route` is set |
| `--make-model --table=suppliers` | `app/Models/Supplier.php`, with mass assignment guarded and conventional secret columns hidden and omitted from generated fields |
| `--show` | `SupplierShow.php` beside the controller, wired to the resource's detail route |
| `--lang=zh_TW` | `lang/zh_TW/brume-suppliers.php` under the application's language path, with a translated page title and a controller fallback |
| `--seed` | `database/seeders/SupplierSeeder.php`, using `firstOrCreate` on example values |
| `--action` | `SupplierAction.php` beside the controller, registered as a batch action that counts selected records |

Each optional output can be selected independently. For a custom key, existing relationships,
or model-specific casts, use `--model` and omit `--make-model` and `--table`. The model template
cannot infer relationships or accept `--repeater`. Check generated fields against your
access policy. Secret-name detection is a heuristic. The seeder supplies a sample for the
first visible `name`, `title`, `label` or `subject` column, otherwise its list starts empty.
Review required columns and foreign keys before running `php artisan db:seed --class=SupplierSeeder`.

An identical rerun skips unchanged files. A different existing output blocks the whole plan
before writing. `--force` permits replacing the controller only. Keep hand edits by reviewing
`--diff` and applying the desired changes yourself. A configured routes file is extended only
when the route is missing and the result parses. Output paths must stay under the project
root containing the application directory. The command refuses traversal and symbolic links
in output paths, including the route destination. Run with exclusive access to the project
directory. File writes across multiple directories are not a filesystem transaction.

A model whose short name is taken in the generated file (`Form`, `Grid`, `Resource`, `OptionSource` or the
controller itself) is imported with an alias such as `FormModel`.

The fields are a guess from the table, the model's casts and the column names. Read the file and adjust
it; it is plain code you own, and running the command again does not merge with your edits.

| Column | Form field | List |
|---|---|---|
| primary key, `created_at` | not in the form | shown, sortable |
| `updated_at`, `deleted_at`, `remember_token`, generated columns, model `$hidden` columns and columns outside a `$visible` list (except `password`) | not in the form | not shown |
| `boolean` cast, `tinyint(1)` or boolean | `switch` | 是 / 否 |
| backed enum cast, MySQL `enum(...)` | `select` with the values | shown |
| `*_id` whose model exists next to yours (by foreign key table or by name) | `select` with remote options from that model, labelled by its `name`/`title`/`label`/`username`/`email` column | shown |
| decimal | `decimal` with the scale (`min(0)` when unsigned) | `numeric()` |
| integer | `number` (`min(0)` when unsigned) | `numeric()` |
| float / double | `number` with `step(0.01)`, so it takes decimals | `numeric()` |
| date, datetime / timestamp, time, year | `date`, `datetime`, `time`, `year` | shown |
| `array`/`json` cast or JSON column | flat string lists and objects with a compatible cast and JSON default generate `list` or `keyValue`. Ambiguous shapes keep a commented-out `textarea` under a `// TODO` to pick keyValue, list or repeater (a textarea would store the array as a string) | not shown |
| text types | `textarea` | not shown |
| `email`, `*_email` / `url`, `link`, `website`, `*_url` / `password` | `email` / `url` / `password` | password not shown |
| other strings | `text` with `rules('max:N')` when the length is known | shown |

A column that is not nullable and has no default is `required()`. The password never is, so an edit can
leave it empty; when its column is NOT NULL the file carries a `// TODO` that a new record needs one. MySQL
`set(...)` and other types not listed become `text`. Labels are the column comments, else the column name as a headline (`contact_email`
→ `Contact Email`). The list shows the key, the first six other shown columns and `created_at`;
model `$hidden` columns are left out, and the first `name`/`title`/`label`/`subject`/`username`/
`email`/`number` column (else the first text column) links to the edit page (`primary()`). Relations
(repeaters, relation pickers), filters and Show pages are not generated. SQLite keeps no column
comments or lengths, so on SQLite labels are headlines and there is no `max` rule.

### 4. Register a custom component (`--frontend` only)

A custom component is a React component plus one line in `resources/js/brume/components.ts`:

```tsx
// resources/js/brume/components/StockBadge.tsx
export function StockBadge({ low, context }: { low: number; context: { row: Record<string, unknown> } }) {
  const stock = Number(context.row.stock);
  return <span className={stock <= low ? 'text-danger' : 'text-text'}>{stock}</span>;
}
```

```ts
// resources/js/brume/components.ts
import { StockBadge } from './components/StockBadge';

export const components = { StockBadge };
```

Then use it by name from PHP; the array becomes the component's props, and list cells also get
`context` (`row`, `column`):

```php
$grid->column('stock', '庫存')->component('StockBadge', ['low' => 5]);
```

Dashboards take components the same way: `Dashboard::make('儀表板')->component('SalesChart')`.
Styling uses Brume's tokens as plain Tailwind utilities (`bg-surface`, `text-text-muted`,
`text-danger`, ...). In precompiled mode an unknown component shows an error that tells you to
switch to `--frontend`, instead of an empty slot.

## Grid

`Grid::make()` takes a model class or a query; the list, the `_brume` endpoints (actions, inline
editing, remote options) and the Excel export all start from that query. A complete example is
the workbench's `workbench/app/Http/Controllers/OrderController.php`.

### Routes: `Route::brumeGrid`

```php
Route::brumeGrid('shops/{shop}/orders', [ShopOrderController::class, 'index'])
    ->middleware('can:viewAny,App\Models\Order')
    ->name('brume.shop-orders.index');
```

This registers eight routes: the page (`GET shops/{shop}/orders`) and, under
`shops/{shop}/orders/_brume/`, `POST quick-create`, `POST actions/{action}`, `PATCH cells/{id}`,
`GET export`, `GET options/{source}`, `GET reorder` and `POST reorder`. Every endpoint runs **the page's own controller action**, so it goes
through the same middleware (group, route and controller middleware), route model binding and
route caching as the page; the `Grid` the action returns then answers the endpoint instead of
rendering the page. Modifiers chained on the result (`middleware`, `can`, `where*`,
`scopeBindings`, `withTrashed`, `domain`, ...) apply to all eight routes; `name()` names the page.

A grid that declares actions, inline editing, an export or remote filter options on a plain
`Route::get` throws in the `local` environment; elsewhere those features are left out and a
warning is logged.

### Columns

```php
$grid->column('number', '訂單編號')->primary()->hideable(false);  // links to editUrl()
$grid->column('customer.name', '客戶');                           // a relation (eager load it)
$grid->column('amount', '金額')->numeric()->sortable()->width('8rem')
    ->display(fn (int $value) => number_format($value))           // shown value…
    ->exportUsing(fn (int $value) => $value);                     // …and the Excel cell
$grid->column('updated_at', '更新時間')->hidden();                 // off until shown from 顯示欄位
$grid->editUrl(fn (Order $order) => route('brume.orders.edit', $order));
```

- Column keys are unique, and `_meta` is reserved.
- **A tree column** (`->tree('tree_depth')`, or `->tree(fn (Category $row) => $row->depth)`)
  indents each row by its depth (0 is a root, `null` counts as 0) and joins it to its parent with a
  quiet elbow; the cell keeps its display, so a `primary()` name stays the edit link, underlined on
  the text alone. The grid does not reorder rows: the query must return them in tree order, each
  parent right before its children. A depth that is not a whole number from 0 throws.
- **A column keyed `id` is the row's id** (`row.id`, which actions, inline edits, selection and the
  export send back), so it shows the model key unchanged: `display()`, `label()`, `image()`,
  `downloadable()`, `table()` and inline editing throw on it. For a formatted number, declare
  another key that reads the model:
  `$grid->column('no', '編號')->display(fn ($value, Order $row) => sprintf('#%05d', $row->id))`.
- `editUrl()` and the URLs of `link()`, `button()`, `image()` and `downloadable()` may only be
  `http`, `https`, `mailto`, `tel` or relative. Another scheme (`javascript:`) makes `editUrl()`
  throw in `local` and is dropped (and logged) elsewhere; a display shows plain text instead.

### Sorting, search and paging

- `sortable()` on a column lets its header sort (`?sort=amount`, `?sort=-amount`); a dotted key
  needs the closure, `sortable(fn (Builder $query, string $direction) => ...)`.
  `defaultSort('created_at', 'desc')` applies when the URL asks for none. Every sort ends with the
  primary key, so pages never repeat or skip rows.
- `quickSearch('number', 'customer.name', fn (Builder $q, string $term) => ...)` searches `?q=`
  with a case-insensitive "contains" on each column, joined with OR;
  `quickSearchPlaceholder('搜尋訂單編號或客戶')` sets the hint.
- `perPage(15)` and `perPageOptions([15, 50, 100])` (`?per_page=`). Invalid paging, sort or
  per-page values fall back to the defaults instead of failing. A `?page=` past the last page
  redirects to the same URL at the last page (every other parameter kept), so the address and
  the pager agree.
- `emptyState('還沒有訂單', '建立第一筆訂單後會顯示在這裡。', '新增訂單', route(...))` replaces the
  empty list's copy.

### 拖曳排序

列表可以直接拖曳排序，不必另外寫排序頁。每一列左側有固定顯示的拖曳把手（按鈕名稱「拖曳排序：{名稱}」）；
鍵盤上，聚焦把手後按 Space／Enter 拿起，↑／↓ 移動（樹狀再加 →／← 縮排或取消縮排），Space／Enter 放下，
Esc 取消。成功後出現「已更新順序」提示與「復原」按鈕。

- `orderable('sort')`：排序欄位 `$column`（預設 `order`），`$direction` 為 `asc`（預設，從 1 起編號）或
  `desc`（第一列得到最大的數字），`$label` 是「調整順序」視窗每列顯示的屬性（預設主欄位，再沒有就用第一欄）。
  排序範圍是交給 `Grid::make()` 的基礎查詢（含條件、global scope 與軟刪除），不含使用者的搜尋、篩選與排序。
  排序值為 NULL 的列排在最後，第一次儲存時一起編號。列表依這個順序顯示，所以不能搭配 `defaultSort()`。
  套用欄位排序、搜尋或篩選時，把手會停用（`aria-disabled`），並提示「請先清除排序／篩選，或使用「調整順序」」；
  工具列的「調整順序」開啟視窗，依名稱列出範圍內全部項目，提供「置頂」／「置底」與「儲存」／「取消」，
  可跨頁調整。「調整順序」視窗與整批儲存最多 1000 筆，範圍內超過時回 422「項目太多，無法一次調整順序」；單筆拖曳沒有上限。
  範圍很大時，請替排序欄位與範圍條件欄位（例如 `where('shop_id', ...)`）建立索引。
- `treeView('parent_id', 'order', maxDepth: 2, root: null, addChild: true)`：以樹狀顯示並拖曳排序與換上層。
  `$parent` 是上層欄位，`$order` 是同層順序（NULL 排最後，第一次儲存時編號）。根節點的上層值預設是 NULL；
  從 Dcat 搬來的資料表通常用 `0`，請傳 `root: 0`。樹狀一次載入並顯示範圍內全部列，不分頁也沒有筆數上限，適合小型的樹；
  上層不在範圍內的列視為根節點，在根節點之間調整順序時保留原本的上層值，拖進某個節點底下才會改寫。
  `maxDepth` 限制層數（根為第 1 層），到上限的節點不能再被放進子層（沒有放置目標，鍵盤縮排會被忽略）；
  已經超過上限的舊資料仍可在原本的上層底下調整順序。
  有 Resource 時，每個節點的列選單有「新增子項」（`addChild`），會前往新增頁並預填上層欄位；`addChild` 也可以是
  `fn (Model $row): bool`，只讓它回傳 true 的節點有這個操作（到 `maxDepth` 的節點仍然沒有）。工具列有「全部展開」／「全部收合」，
  每個節點也可個別展開。樹狀列表不能搭配 `orderable()` 與 `defaultSort()`，也沒有搜尋、篩選、欄位排序、批次動作與行內編輯。
- `orderSaved(fn (array $changedIds) => ...)`：順序儲存後、在同一個 transaction 內呼叫，參數是值有變動的列的 id；
  丟出例外會讓整次排序 rollback。寫回只更新有變動的列：在同一個 transaction 內，每一筆有變動的列各用 query builder
  送出一個 UPDATE，不觸發 model 事件，也不動 `updated_at`，所以要同步快取或 materialized path 時請在這裡處理。
  沒有任何變動時不會呼叫。沒有 `orderable()` 或 `treeView()` 卻呼叫 `orderSaved()`，建立列表時會丟出 `LogicException`。

`orderable()` 和 `treeView()` 是兩種互斥的模式，同一個 Grid 只能擇一（兩者都呼叫會丟出例外）。
排序欄位不能同時是行內編輯欄位：若該欄位（或 `switch()`／`switchGroup()` 涵蓋的屬性）也設了 `editable()`，
會丟出 `LogicException`（「排序欄位「sort」由 orderable() 管理，不能同時行內編輯…」）：先呼叫 `editable()` 時，
在 `orderable()` 當下丟出；否則在建立列表時丟出。請拿掉那個欄位的 `editable()`。
`orderable()` 或 `treeView()` 搭配 `defaultSort()` 也會在建立列表時丟出 `LogicException`（不論呼叫先後），
因為列表必須依排序欄位顯示，拖曳的結果才對得上；請拿掉 `defaultSort()`。

排序的 `_brume/reorder` 端點（`POST` 儲存順序、`GET` 列出「調整順序」的項目）是寫入端點，和行內編輯的 `cells`
端點一樣執行列表頁的 controller action（Resource 為 `index`），套用同一組 middleware；只保護 edit／update 路由的應用程式，
也要一併保護這個端點。

列表模式：

```php
$grid->quickSearch('title')->orderable('sort')->perPage(20);
$grid->orderSaved(fn (array $ids) => Banner::whereKey($ids)->get()->each->flushCache());
```

樹狀模式（另一個 Grid，不要和上面放在一起）：

```php
$grid->treeView('parent_id', 'position', maxDepth: 3);
$grid->orderSaved(fn (array $ids) => Category::whereKey($ids)->get()->each->refreshTreePath());
```

### Filters

`$grid->filters()` holds the panel filters (under 「篩選」), hidden filters, selector pills and
scopes; `$column->filter()` adds one in the column header. Each reads `filter[key]` from the URL.

```php
$filters = $grid->filters()->columns(2);
$filters->equal('status', '狀態')->select(Order::STATUS_LABELS)->default('paid');
$filters->in('category', '分類')->multipleSelect($categories);
$filters->between('amount', '金額')->number();
$filters->between('created_at', '建立時間')->date();
$filters->equal('customer', '客戶', 'customer_id')->remoteSelect(Customer::where('shop_id', $shopId), 'name');
$filters->newline();
$filters->group('stock_rule', '庫存條件', ['equal', 'gt', 'lt'], 'stock')->number();
$filters->where('vip', '只看 VIP', fn (Builder $q, $value) => $q->whereHas('customer', ...));
$filters->hidden('customer_id');                    // ?filter[customer_id]=5 from a link
$filters->scope('this_month', '本月', fn (Builder $q) => $q->where('created_at', '>=', now()->startOfMonth()));
$filters->selector('stage', '狀態', Order::STATUS_LABELS, multiple: true, column: 'status');

$grid->column('sku', '貨號')->filter('startWith');
$grid->column('price', '售價')->numeric()->filter('between');
```

- Conditions: `equal`, `notEqual`, `like`, `ilike`, `startWith`, `endWith`, `gt`, `lt`, `ngt`,
  `nlt`, `between`, `in`, `notIn`, `findInSet`, `date`, `day`, `month`, `year`, `group` (an
  operator picked next to the value), `where` and `whereBetween` (your closure). The third
  argument is the database column when it differs from the key (`meta->color` for a JSON path,
  `customer.name` through a relation).
- Inputs: `text()` (the default), `number()`, `date()`, `select()`, `multipleSelect()`,
  `radio()`, `checkbox()`, `remoteSelect()` and `remoteMultipleSelect()`.
- `remoteSelect(Model::class or a Builder, $labelColumn, $valueColumn = key, $searchColumns)`
  loads its options page by page from the `options` endpoint. The options come from the query you
  pass, not from the grid's: on a grid limited to one shop, pass a Builder limited the same way.
  Its label, value and search columns may not be in the model's `$hidden`.
- `default()` gives a filter a value **only while the URL has no `filter` parameter at all**. Any
  `filter` parameter turns every default off, including an empty `filter[status]=` and a bare
  `filter=`: when the user removes the last filter (a chip's ✕, a header filter's 「清除」,
  deselecting a pill, 「清除所有篩選」), the page sends `filter=`, so a removed default stays removed
  and 「清除所有篩選」 shows the unfiltered list.
- Header filters (`$column->filter($type, $options)`) take `between`, `checkbox`, `equal`, `gt`,
  `in`, `input` (contains), `like`, `lt`, `ngt`, `nlt` and `startWith`; `in` and `checkbox`
  need `$options`.

Some conditions depend on the database; see
[Filters that depend on the database](#filters-that-depend-on-the-database).

### Displays

One display per column; the value is the attribute (after `display()`):

| Display | Shows |
| --- | --- |
| `label($options, $tone)`, `badge($tone)` | a pill per value (`$options` maps values to text, or to `[text, tone]`) |
| `link(fn ($row) => $url, external: true)`, `button(fn ($row) => $url)` | a link, or a link styled as a button |
| `image($width, $height)`, `downloadable()` | one or more images / files (URLs, or `['url' => ..., 'name' => ...]`) |
| `limit($length)`, `copyable()`, `qrcode($size)`, `progressBar($max)` | shortened text with the rest on click, a copy button, a QR code, a bar |
| `table(['size' => '尺寸', ...])` | a small table of a list of rows, only the declared keys |
| `expand(fn ($row) => Content::..., $label)`, `modal(fn ($row) => Content::..., $title, $label)` | content under the row, or in a dialog: `Content::text()`, `Content::table()`, `Content::component()` |
| `component('StockBadge', $props)` | your own React component (`--frontend`) |

### Inline editing

```php
$grid->column('status', '狀態')->label($statuses)->editable(Editor::select(Order::STATUS_LABELS));
$grid->column('slogan', '標語')->editable(Editor::text(20), ['required', 'string']);
$grid->column('price', '售價')->numeric()->editable(Editor::number(0, 99999, 10), ['required', 'integer']);
$grid->column('channels', '通路')->editable(Editor::checkbox($channels)); // cast the attribute to an array
$grid->column('is_active', '上架')->switch();
$grid->column('flags', '標記')->switchGroup(['is_featured' => '精選', 'is_new' => '新品']);
```

Editors: `text`, `textarea`, `number`, `select`, `radio`, `checkbox`, `switch` and `switchGroup`.
The second argument holds Laravel validation rules; the options of `select`, `radio` and
`checkbox`, a switch's boolean and the editor's bounds are added for you. A save is a `PATCH` to
the `cells` endpoint with the row looked up in the grid's query, and a 422 shows the message next
to the cell.

**Inline edits bypass `$fillable`.** The column declaration is the allowlist: only a column
declared `editable()`, `switch()` or `switchGroup()` can be written, and only the declared
attributes, with your rules. Declare a column editable only for users who may change it (see
[Permissions](#permissions)). Relation columns (dotted keys) cannot be edited yet.

### Actions

```php
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\Feedback;

$grid->rowActions(
    Action::make('ship', '標記出貨')->icon('truck')->exposed()
        ->visible(fn (Order $order) => $order->status === 'paid')
        ->handle(fn (Collection $orders) => $orders->each->ship()),
);
$grid->batchActions(
    Action::make('ship', '標記出貨')->confirm('將 {count} 筆訂單標記為已出貨？')
        ->handle(fn (Collection $orders) => Feedback::toast('success', "{$orders->count()} 筆已出貨")->refresh()),
);
$grid->tools(Action::make('sync', '同步庫存')->icon('refresh-cw')->handle(fn () => Inventory::sync()));
$grid->deletable();   // 刪除 for rows and the selection, with the confirm copy
```

- Row actions sit in each row's ⋯ menu (and its right-click menu); up to two `exposed()` ones
  also show as buttons. Batch actions show while rows are selected; tools sit in the toolbar. Links,
  dropdowns and dialogs can join both the toolbar and the row menu: see [列表工具](#列表工具-list-tools).
- `handle(fn (Collection $models, Request $request): ?Feedback)` gets one model for a row action,
  the selection for a batch, none for a tool. `danger()`, `confirm($title, $description,
  $confirmLabel)`, `shortcut('c')` and `icon()` style it.
- **Confirm texts take placeholders**, which the page fills in one pass (a row value that itself
  contains `{count}` is shown as is): `{count}` is the number of rows the action runs on;
  `{label}` is the row's label (the plain text of its primary column, else the first column's, or
  `#<id>`), not the action's label; `{row.<key>}` is that row's `<key>` value as plain text, the
  value the server sent. A server-side `->display()` result is used, but the page's own displays
  (`->label([...])`, `->badge()`, number, currency and date formats) are not applied: a
  `->label()` column `status` shows 已付款, yet `{row.status}` gives `paid`. `{label}` and
  `{row.<key>}` are filled only for a row action run on one row; in a batch action or a tool they
  stay as written, and so does an unknown `<key>` (a typo shows on the page):
  `Action::make('refund', '退款')->confirm('退款訂單 {row.number}？')`.
- Return `Feedback` to say what happens next: `Feedback::toast('success'|'info'|'warning'|'error',
  $message)`, `->refresh()`, `->redirect($url)`, `->download($url, $filename)`. Without one, the
  page shows 「已完成「{label}」」 and refreshes; there `{label}` is the action's own label (e.g. 退款), unlike the row label of a confirm text. Redirect and download URLs are checked like
  `editUrl()`.
- **Actions run on the grid's base query, not on the list's filters** (R23). The ids in a request
  are looked up in `Grid::make()`'s query, with its conditions and global scopes, so an id the
  list could never show answers 404; the search, filters, scope and paging of the list the user
  was looking at are not applied again. Put a restriction that must hold for actions (a shop, a
  tenant) on the base query, not in a filter.
- `deletable()` deletes each row with `$model->delete()`, so model events fire and soft deletes
  are kept; rows a `deleting` listener keeps are reported as not deleted.

#### Transactions and one-time actions

An action runs inside a database transaction on the model's connection, and a thrown exception
rolls it back. The rollback covers only database writes on that connection: mail, HTTP calls,
files, queued jobs and writes on other connections have already happened. Run those after the
commit with `DB::afterCommit()`, or make the job or listener `ShouldQueueAfterCommit` and the
event `ShouldDispatchAfterCommit`.

For a one-time action (refund, ship, issue an invoice), check the state again inside the action
with a row lock, so two clicks or two admins cannot both run it. A `ValidationException` rolls the
whole action back and shows its message:

```php
Action::make('refund', '退款')->handle(function (Collection $orders) {
    $locked = Order::query()->whereKey($orders->modelKeys())->lockForUpdate()->get();

    if ($locked->contains(fn (Order $order) => $order->status !== 'paid')) {
        throw ValidationException::withMessages(['ids' => '有訂單已經退款，請重新整理後再試一次。']);
    }

    $locked->each->update(['status' => 'refunded']);
});
```

### Export

`exportable($filename = null)` adds 「匯出 Excel」: all matching rows, the current page or the
selected rows, as an `.xlsx` of the columns (the shown value, or `exportUsing(fn ($value, $row) =>
...)`; leave a column out with `exportable(false)`). The export uses the list's search, filters and
sort; text that looks like a formula is written as text. The file name defaults to
`{title}-{Y-m-d-His}.xlsx`.

### More about columns and queries

- **Relation columns.** A dotted column such as `customer.name` reads the relation on every row.
  Eager load it on the base query, or the list and the export run one query per row (N+1):

  ```php
  $grid = Grid::make(Order::query()->with('customer'));
  $grid->column('customer.name', '客戶');
  ```

- **Hidden attributes.** A column that reads an attribute in the model's `$hidden` (directly or
  through a relation) is refused in the list unless it has a `display()` closure, which decides
  what is shown. The export refuses it unless the column has `exportUsing()` (or
  `exportable(false)`), and inline editing refuses it behind a `display()` closure, because the
  stored value would be sent as `_meta.raw`. `table()` cells and remote options refuse hidden
  attributes too.
- **Decimals.** MySQL returns a `decimal` column as a string. Cast it (`'decimal:2'`) or declare the
  column `numeric()` so the export writes it as a number.
- **String keys** are matched exactly. With MySQL's default case-insensitive collation the
  database also returns the row `abc` for the id `ABC`; Brume answers 404 for it, as SQLite and
  PostgreSQL do.
- **Host tests.** The endpoints keep working under `$this->withoutMiddleware()` and `Event::fake()`.

### Filters that depend on the database

Brume uses only Laravel's cross-database query builder, plus an ANSI `LIKE ? ESCAPE '!'` with
`LOWER()` for case-insensitive matching. These conditions still behave differently between
databases; `FilterCondition::driverNote()` returns the same notes.

| Condition | SQLite | MySQL | PostgreSQL |
| --- | --- | --- | --- |
| `like`, `startWith`, `endWith` | case-insensitive for ASCII letters | follows the column collation (the default `_ci` ignores case) | case-sensitive |
| `ilike` | `LOWER()` folds ASCII letters only (`É` and `é` differ) | `LOWER()` on both sides | `lower()` takes text columns only; a numeric column errors |
| `findInSet` | portable `=` / `LIKE` on the comma-separated list | same (no `FIND_IN_SET()`) | same |
| `in` / `notIn` with `->json()` | no `whereJsonContains`: falls back to `LIKE` on `"value"` in the JSON text, string items only, ASCII case ignored | `whereJsonContains` | `whereJsonContains` |
| JSON path column (`meta->color`) | needs JSON1 (built in since 3.38) | 5.7 or later | `json` or `jsonb` column |

`findInSet` uses no index, and its items must be stored without spaces around the commas.

### Not-found page

A signed-in visit to an unknown path under the Brume prefix (for example `/admin/nope`) answers
404 with the error page inside the shell: 「找不到這個頁面」, with a 「回到首頁」 link. A guest is sent
to the login page; paths outside the prefix are left to Laravel.

- A JSON request that is not an Inertia visit (`Accept: application/json`, as `fetch` or axios
  send it) gets `{ "message": "找不到這個頁面" }` with 404 instead of the page.
- The not-found route is a GET fallback, so another method on an unknown path (`POST
  /admin/nope`) answers 405 Method Not Allowed.
- Laravel matches `Route::fallback` routes in the order they were registered. If your app
  registers its own `Route::fallback` before Brume's service provider boots, that one answers
  `/admin/<unknown>` too. Register the app's fallback after Brume's, or limit it to your own
  prefix or domain.
- With an empty `route.prefix` and no `route.domain`, Brume registers no fallback: it would catch
  every unknown path of the app and send guests to the admin login. Unknown paths then get
  Laravel's own 404. On an admin domain of its own (`route.domain`) the fallback stays.

## 自訂頁面與 Widgets (custom pages and widgets)

A controller can return a `Brume\Page\Page`: a page laid out freely in rows and columns that holds
widgets, any number of forms and **at most one Grid**. The workbench has three demos under the menu
group 「自訂頁面」: `WidgetGalleryController` (every widget in each state), `CategoryBoardController`
(a tree Grid next to an embedded create form with an upload and a remote select) and
`OrderSummaryController` (tabs, a Grid in a tab whose toolbar has a dropdown with an action, a dialog form, a paged dialog
table and a lazy modal).
The workbench home is a `Page` too (`DashboardController`: an Alert while a showcase item is sold
out, then built-in metric cards, see [指標卡](#指標卡-metric-cards)).

```php
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Widgets\{Alert, Box, Card, Text};

Route::get('overview', fn () => Page::make('總覽')
    ->description('今天的狀況')
    ->body(Alert::make('庫存偏低，請盡快補貨。', '提醒')->warning())      // one full-width row
    ->row(fn (Row $row) => $row                                       // a row of columns (widths 1-12)
        ->column(8, Card::make('訂單', Text::make('...')))
        ->column(4, Box::make('備註', Text::make('...'))->tone('info'))))
    ->name('brume.overview');
```

`Page::row(...)` takes a closure that receives a `Row`, a built `Row`, or any other node (which becomes a
full-width row of its own); `Page::body(...)` adds one full-width row holding the nodes. `Row::column(width, ...nodes)`
takes a width from 1 to 12 and at most 12 columns per row; below the `md` breakpoint every row stacks into one
column. Rows nest (`Column::row(...)`, or a Card or Tab holding a `Row`) at most 4 deep. A declaration
mistake (a width outside 1-12, an unknown tone, a second Grid, ...) throws an exception in Traditional Chinese that
names the widget.

### Widgets

All of them live in `Brume\Widgets`. **Every string is rendered as plain text**: markup in a title, label or
cell shows as characters. HTML enters a page only through `Html::make()`, which the front end cleans with the
`brume.html` rules; Markdown goes through the same renderer as the `markdown` field.

| Widget | What it is |
| --- | --- |
| `Card::make($title, ...$children)` | A card. `description()`, `tone()` (a colour bar), `collapsible($collapsed = false)`, `flush()`, `tools(...)`. May hold a Grid or a Form. |
| `Box::make(...)` | The same as `Card` (the Dcat name). |
| `Alert::make($text, $title = null)` | `info()` (default), `success()`, `warning()`, `danger()`, `dismissible()`; `tone('neutral' / 'accent' / 'success' / 'warning' / 'danger' / 'info')` for any of the six tones, including the two the shortcuts do not cover. |
| `Callout::make($text, $title = null)` | A quiet note with a colour edge: `tone('neutral' / 'accent' / 'success' / 'warning' / 'danger' / 'info')`. |
| `Tabs::make($key)` | `tab($key, $label, ...$children)`, `link($key, $label, $url)`, `badge($tabKey, $n)`, `tooltip($tabKey, $text)`. |
| `Table::make($headers, $rows)` | Headers are `key => label`; a row is a list of cells (or `key => cell`) as long as the headers. A cell is text, `Table::badge($text, $tone)` or `Table::link($text, $url, $newTab)`. `align($key, 'start' / 'center' / 'end')`, `tooltip($key, $text)`, `empty($text)`, `striped()`. |
| `Markdown::make($text)` | Rendered Markdown (the batch-2b renderer, no raw HTML). |
| `Code::make($code)` | A code block: `language()`, `lineNumbers()`, with a copy button. |
| `Text::make($text)` | A paragraph; `tooltip($text)`. |
| `Html::make($html)` | Sanitised HTML. |
| `Button::make($label, $url)` | A link styled as a button: `variant('primary' / 'secondary' / 'outline' / 'ghost' / 'danger')`, `icon()`, `newTab()`, `tooltip()`. |
| `Dropdown::make($label)` | A menu of links: `link()`, `divider()`, `disabled($label)`, `icon()`, `variant()`, `tooltip()`. On a page it runs no server action; in a Grid's toolbar it may also hold actions (`action()`, see [列表工具](#列表工具-list-tools)). |
| `Divider::make($label = null)` | A rule, optionally with a label. |
| `Component::make($name, $props)` | A component registered in `resources/js/brume/components.ts`, the same reference `Dashboard::component()` uses. |
| `Modal::make($label, $title)` | A trigger button and a dialog. `body(...$nodes)` is **static** (sent with the page); `lazy($url)` is fetched when the dialog opens. Exactly one of them. |
| `DialogForm::make($label, $url)` | A trigger that opens the form a host route answers (a Resource's `create` / `edit` route works), loaded and saved like a Grid's modal form. |
| `DialogTable::make($label, $title, $url)` | A trigger that opens a table fetched from `$url` with `?page=N` and a pager. |

`Card::tools(...)` accepts `Button`, `Dropdown`, `Modal`, `DialogForm` and `DialogTable`. The three dialog widgets take
`icon()`, `variant()`, `tooltip()` and `size('sm' / 'md' / 'lg')` for the trigger and the dialog. Tab keys and tabs keys
may use letters, digits, `_` and `-` only (they appear in the URL hash). A `Tabs` inside lazy modal content or a `Fragment`
writes into the same URL hash as the page's own tabs, so give it a key the page does not use (a fragment `Tabs::make('summary')`
on a page that already has `summary` would switch together with it).

**URLs.** Every URL a widget is given must be an absolute `http(s)://` URL or a path that starts with a single `/`.
Anything else (`javascript:`, `data:`, `//host`, a relative path, ...) is a declaration error, so use `route('name', [], false)` or
`url()` helpers. **`Modal::lazy()`, `DialogForm` and `DialogTable` are stricter: they take only a path on this site** (a single
leading `/`, such as `route('name', [], false)` gives). A full `https://...` URL throws a declaration error, because the request they
send carries the session's CSRF token and must not leave your origin. The one exception is a `Table::link()` cell, which is usually record data: it throws in the `local`
environment, and elsewhere reports the error once and shows the plain text.

**Tabs and the URL.** The selected tab lives in the URL **hash**, `#<tabsKey>=<tabKey>` (several tab sets are joined
with `&`), never in the query string, which the Grid owns. Switching tabs sends no request and adds no history entry; an
unknown or missing key selects the first tab. Arrow keys move focus along the tab list and Enter or Space selects.

### One Grid per page: `Route::brumePage`

```php
Route::brumePage('category-board', CategoryBoardController::class)->name('brume.category-board');

// the action returns a Page that holds the Grid
Page::make('分類管理')->row(fn (Row $row) => $row
    ->column(7, $grid)                                   // the Grid
    ->column(5, Box::make('新增分類', $form)));          // and a form
```

`Route::brumePage` registers exactly the routes `Route::brumeGrid` does (the page and the eight `_brume` endpoints), and the
Grid inside the returned `Page` answers the endpoints: cell edits, actions, export, reorder and remote options behave as on a
`brumeGrid` route, behind the same middleware. A `_brume` request on a page without a Grid answers 404. The Grid may sit in a
row column, a card or a content tab; **a second Grid, or a Grid in a modal or fragment, is a declaration error**. A
`Page` with a Grid on a plain `Route::get` behaves as a Grid does today (see [Routes](#routes-routebrumegrid)).

**Cost of a page route.** Every `_brume` endpoint request on a `brumePage` route (a cell edit, a remote-options call, an export)
runs the controller action first, so the queries of every widget on the page run for each of them before the Grid answers.
Build expensive widget data only for the page itself: `if (! GridRouteRegistrar::isEndpointRequest(request())) { ... }`
(`Brume\Grid\GridRouteRegistrar`).

### Forms in a page

`Page` accepts any number of forms (`Form::make(...)`). Each is a full form that submits by XHR to **its own URL**:

```php
$form = Form::make(ProductCategory::class)
    ->id('new-category')                                      // required when the page has 2+ forms
    ->name('分類')
    ->submitTo('post', route('brume.category-entries.store', [], false))
    ->optionsUrl(route('brume.category-entries.options', [], false))   // remote selects ask here
    ->uploadUrl(route('brume.category-entries.upload', [], false));    // uploads go here
```

A page form does not get its endpoints from the page route, so point `submitTo`, `optionsUrl` and `uploadUrl` at a
`Route::brumeResource` (or any route that uses the same form pipeline). Declare the **same fields** on both sides, and give
a form that uploads the same `Form::id()` the resource's form has (an upload is bound to the id of the form that received
it; `ResourceRouteRegistrar::ACTION_KEY` on the route's action holds it; see `CategoryBoardController`). With two or more forms on a
page every form needs an explicit, different `Form::id()`; errors and typed values belong to the form that submitted. A form
cannot sit in a modal's static children or a fragment (the error names `DialogForm`). After a successful save the page reloads, so a Grid
beside the form shows the new row (the form is disabled with 「儲存中…」 until the reload arrives, and focus returns to it). The form's
`Form::after(...)` is followed only when the form calls `after()` explicitly: then the page goes to that call's default destination
(`list`, `edit`, `create` or `view`, from the form's `urls()`; an embedded form shows no after-save picker, and a missing URL or one
that points at the current page reloads in place), and a form that never calls `after()` reloads in place. A redirect
returned by the form's own `saved` hook wins over both. Leaving a form that holds unsaved changes by clicking a link in the app (the sidebar, say) is
not guarded and drops what was typed; only closing or reloading the tab asks first.

**Known limitations of forms in a page.**

- If a Grid visit on the same page (a sort, a search, a page change) is still in flight when an embedded edit form saves, the form
  may show the values from before the save until the next reload.
- After a reload that fails, the form stays disabled until the 30 second timeout ends.

### Fragments: lazy modals and `DialogTable`

A lazy `Modal` and a `DialogTable` fetch their content from an ordinary host route inside the Brume route group (so
authentication and your middleware apply). The browser sends `X-Brume-Fragment: 1`; **without it the route answers 404**.
Return a `Fragment`, or a single display widget (`Alert`, `Callout`, `Markdown`, `Code`, `Table`) which is answered as a one-node fragment:

```php
Route::get('fragments/order-notes', fn () => Fragment::make(
    Alert::make('數字每次打開都會重新計算。'),
    Markdown::make('金額不含運費。'),
))->name('brume.fragments.order-notes');

Route::get('fragments/order-history', fn () => Table::make($headers, $rows)
    ->page(Fragment::requestedPage(), $hasMore));   // a DialogTable asks for ?page=N (1-based)
```

Use `Fragment::requestedPage()` for `?page=`: it never throws on a hand-edited value (missing, text, `0`, negative or huge become a
valid page number). Fragment content may not hold a Grid, a form, or a lazy `Modal` / `DialogTable`. The route runs before the header is
checked, so keep the action cheap or test `request()->header(Fragment::HEADER)` first. A failed fetch (a 500, a 404, a body that is not a
fragment) shows an error with a retry button in the dialog, the dialog still closes, and every opening asks again.
A fragment, a `DialogForm` and a Grid modal form give up after **30 seconds** without an answer: the dialog shows an error with a
retry button, and retry asks again. The 30 seconds are not configurable from `createBrumeApp` yet. A fragment URL on another
origin is refused.

**Behaviour changes in brume-ui 0.1.0-alpha.34.** The URL hash (the selected tab) is now kept across Grid visits (search,
sort, filter, paging) and reloads on a page, even when Laravel answers with a URL whose query is in a different order. The 30 second
timeout now also applies to the forms in the Grid's modals, which used to wait for as long as the request was open.

### Coming from Dcat

| Dcat | Brume |
| --- | --- |
| `Content::row()` / `Column` | `Page::row(fn (Row $row) => $row->column(6, ...))`, widths 1-12 |
| `$content->body($widget)` | `Page::body($widget)` or a column |
| `Card`, `Box` | `Card`, `Box` (the same class) |
| `Alert`, `Callout` | `Alert`, `Callout` |
| `Tab` | `Tabs` (selection in the URL hash; link tabs via `link()`) |
| `Table` | `Table` (cells are plain text, `Table::badge`, `Table::link`) |
| `Dropdown` | `Dropdown` (links; actions too in a Grid's toolbar) |
| `Modal` with a body, or with a lazy `LazyRenderable` | `Modal::body()` (static) and `Modal::lazy($url)` |
| a form shown in a modal | `DialogForm::make($label, $url)` |
| a lazily loaded, paged table | `DialogTable::make($label, $title, $url)` |
| raw HTML in a widget | `Html::make()` (sanitised) |

What is different: strings are never HTML; a page has one Grid; a form never sits in a modal's static children; URLs are
checked at declaration time; lazy content answers a JSON `Fragment` rather than HTML.

## 列表工具 (list tools)

Next to actions, a Grid's toolbar and row menus can hold links, dropdowns and the dialog widgets of the custom pages
(`Button`, `Dropdown`, `Modal`, `DialogForm`, `DialogTable`); a Grid can also keep its first and last columns in place
while the table scrolls sideways (`fixColumns()`) and put adjacent columns under one header (`combine()`). All of it
works the same on a list page and on the Grid embedded in a `Page`. The workbench demos: **Grid 示範**
(`GridShowcaseController`: 品名 and 上市日 fixed, the groups 銷售 and 人氣, a toolbar with a 常用檢視 dropdown, a link,
a CSV import form and its log, and the exposed 調整庫存 row form), **商品分類** (`ProductCategoryController`: a lazy
dialog, two links and a form on each row's ⋯ menu) and **訂單摘要** (`OrderSummaryController`: a dropdown with an
action on the Grid in the 最近訂單 tab).

### Toolbar

```php
use Brume\Grid\Actions\{Action, Feedback};
use Brume\Widgets\{Button, DialogForm, DialogTable, Dropdown, Markdown, Modal};

$grid->tools(
    Dropdown::make('常用檢視')->icon('list-filter')
        ->link('廚房用品', route('brume.grid-showcase.index', ['filter' => ['category' => 'kitchen']], false))
        ->link('燈具', route('brume.grid-showcase.index', ['filter' => ['category' => 'lighting']], false))
        ->divider()
        ->action(Action::make('count_sold_out', '檢查缺貨')->handle(fn () => Feedback::toast('info', '...')->refresh())),
    Button::make('商品分類', route('brume.product-categories.index', [], false))->icon('folder-tree'),
    DialogForm::make('匯入庫存', route('brume.stock-imports.create', [], false))->icon('upload'),
    DialogTable::make('匯入紀錄', '匯入紀錄', route('brume.fragments.stock-imports', [], false)),
    Modal::make('格式說明', '匯入格式')->body(Markdown::make('每行一筆「貨號,庫存」。')),
);
```

- `tools()` takes `Action`, `Button`, `Dropdown`, `Modal`, `DialogForm` and `DialogTable`; every call adds to the
  toolbar. On screen the built-in 「調整順序」 button (`orderable()`) comes first, then the tools in declaration order,
  then 匯出 Excel. The Tab order is the same.
- `Dropdown::action(Action)` puts a tool action in the menu. It runs like any tool action (same endpoint, `confirm()`,
  `form()`, feedback); its key must be unique across the whole toolbar, dropdowns included. A dropdown that holds an
  action is accepted only in a Grid's toolbar; on a page or a card it is a declaration error. There are no nested
  dropdowns. Dropdown links are real links, so Ctrl-click and middle-click open a new tab.
- A toolbar `Modal` takes static `body()` content (the page rules apply: no Grid, no form in it) or `lazy($url)`.
  The URL rules of the widgets apply unchanged (see [Widgets](#widgets)); a Closure URL is a declaration error here
  (only row tools choose a URL per row).
- After a toolbar `DialogForm` saves, the Grid reloads the page it shows, keeping the search, filters, sort, page and
  URL hash, unless the form's `saved` hook redirects or the form declares going to the view page.
- Tool actions need the Grid's action endpoint (`Route::brumeGrid`, `brumeResource` or `brumePage`). On a plain
  `Route::get` outside `local` the toolbar leaves out its actions and the dropdowns' action items, as before.
- An action with both `confirm()` and `form()` asks the confirm first, then shows the form. Cancelling the confirm
  sends nothing and opens no form.

### Row tools

```php
$grid->rowActions(
    Modal::make('分類商品', '分類商品')->lazy(fn (ProductCategory $category) => $category->products_count > 0
        ? route('brume.fragments.category-products', $category, false)
        : null),                                                                   // absent on an empty category
    Button::make('查看商品', fn (ProductCategory $category) => route('brume.products.index', ['filter' => ['category_id' => $category->getKey()]], false)),
    Button::make('上層分類', fn (ProductCategory $category) => $category->parent_id === null
        ? null
        : route('brume.product-categories.edit', $category->parent_id, false))->key('parent'),
    DialogForm::make('分類資料', fn (ProductCategory $category) => route('brume.category-entries.edit', $category, false)),
);
```

- `rowActions()` takes `Action`, `Button`, `Modal`, `DialogForm` and `DialogTable`. They share the row's ⋯ menu and
  right-click menu in declaration order; 新增子項 and 刪除 stay last. Row tools work on tree views and orderable Grids.
- The URL of a row tool is a string (the same for every row) or a Closure `fn (Model $row): ?string` called for each
  row. **`null` leaves the tool off that row.** A URL the widget refuses (`Button` takes what `Guard::href` takes,
  the dialog widgets only a path on this site) or a Closure that throws: an exception in the `local` environment;
  elsewhere it is reported once per tool and request and the tool is left off that row, the rest of the row unaffected
  (the `Table::link()` rule).
- **A row `Modal` must be `lazy()`**: the content would otherwise be sent once per row, so `body()` is a declaration
  error. Row dialogs load when they open, one at a time, and closing one returns focus to what opened it (the row's ⋯
  button or its exposed button).
- Every tool has a key, `<kind>-<n>` by default (`link-1`, `modal-0`, ...; `n` is the position among all the
  `rowActions()` entries) or `key('...')`. A key may not repeat another tool's or an action's (`delete` and the
  新增子項 action included).
- `exposed()` shows a tool as a button in the actions column, like an exposed action, with `icon()` and the label.
  `variant()` is ignored on a row tool: the method exists (the widgets share it with the page) but a row tool does
  not send it. **At most two entries per row are exposed, actions and tools counted together.** More than two is a
  declaration error in the `local` environment only, checked when `rowActions()` is called; elsewhere nothing is
  thrown or logged, every entry keeps its `exposed` flag, and the row shows the first two exposed entries it has as
  buttons (in menu order) while every entry stays in the ⋯ menu.
  The actions column grows to fit its exposed buttons; on a 390 px phone one 「icon + label」 button already takes
  about half the visible table, so keep exposed buttons for lists that are mostly used on a desktop.
- After a row `DialogForm` saves, the Grid reloads the page it shows (search, filters, sort and hash kept), with the
  same exceptions as in the toolbar. After an inline cell edit or a row action the refreshed row keeps its tools.
- `icon()`, `tooltip()` and `size()` work as on a page; `Button::newTab()` opens the link in a new tab.

### Fixed columns and grouped headers

```php
$grid->fixColumns(1, 1);                          // the first and the last declared column
$grid->combine('銷售', ['price', 'stock']);
$grid->combine('人氣', ['rating', 'views']);
```

- `fixColumns(int $left, int $right = 0)` keeps the first `$left` and the last `$right` declared columns in place
  while the table scrolls sideways (hidden-by-default columns count). The selection checkbox and the drag handle
  stay with the left part; the actions column stays on the right as before. A fixed column the user hides is gone,
  not replaced by its neighbour. Fixed cells are opaque in every row state, light and dark.
- `combine(string $label, array $keys)` puts the columns `$keys` under one header cell (one level). The keys must be
  declared, adjacent, in one group only and all fixed or all not fixed; a mistake is a declaration error naming the
  Grid and the key. Sorting and column filters stay on the column headers. The group header is
  `th scope="colgroup"` and every cell is announced with group and column name. Hiding a grouped column narrows the
  group; hiding all of them removes it.
- The Excel export keeps one header row: a grouped column is headed 「群組名／欄名」 (`銷售／售價（NT$）`), the others keep
  their label; the column order is unchanged.
- **A tree view (`treeView()`) takes neither `fixColumns()` nor `combine()`**: either one is a declaration error.

### Narrow screens

The toolbar wraps onto more lines; there is no 「more」 menu. Fixed columns switch off below a 640 px wide window,
when together they would take more than half of the table's visible width, and when they would reach the actions
column. Grouped headers always render, on phones too. Exposed row buttons cost width (see above).

**When the page disappears.** When a save makes the current page disappear (on the last page of a filtered list the
saved row no longer matches, say), the reload is redirected to the last page that exists: the URL, the rows and the
pager all show that page, with the search, filters, sort and URL hash kept. This holds for every Grid
(`brumeGrid`, `brumeResource`, the Grid on a `brumePage`); tree views have one page and are not affected.

**Behaviour changes in brume-ui 0.1.0-alpha.35.** A confirm dialog returns focus to what opened it (the button or the
row's ⋯ button). Dropdown link items are real links (Ctrl-click and middle-click work).

**Behaviour changes in brume-ui 0.1.0-alpha.36 and 0.1.0-alpha.37.** A modal form opens without validation errors;
they show after you leave a field or when you save. An action with both `confirm()` and `form()` asks the confirm
first, then opens the form. Clicking 取消 or × on a modal form no longer validates the field you left. A dialog closed
from its discard confirm returns focus to what opened it. Host tests or screenshots that expect an error on open
need updating.

**Upgrading.** `Grid::toSchema()` takes an optional second parameter, `?PageContext $context = null`
(`toSchema(Request $request, ?PageContext $context = null): array`). A host subclass that overrides `toSchema()` must
add it to its signature, or the class no longer loads. On a routed GET whose `page` is past the last page,
`toSchema()` throws an `HttpResponseException` that carries the redirect to the last page. Code that calls
`toSchema()` directly inside a route should let that exception propagate; a host test that calls it on a routed
request with a high `page` gets the exception instead of an envelope.

### Coming from Dcat

| Dcat | Brume |
| --- | --- |
| `$grid->tools(...)` with an HTML string or a `Tools\AbstractTool` | `tools(Button, Dropdown, Modal, DialogForm, DialogTable, Action)` |
| a dropdown of links or actions in the toolbar | `Dropdown::make()->link()->action()` |
| a row action that opens a modal (`Modal` + `LazyRenderable`) | `rowActions(Modal::make(...)->lazy(fn ($row) => ...))` |
| a row link (`$actions->append('<a ...>')`) | `rowActions(Button::make($label, fn ($row) => ...))` |
| `$grid->fixColumns(2, 1)` | `fixColumns(2, 1)` |
| `$grid->combine('金額', [...])` | `combine('金額', [...])` |

What is different: no raw HTML or custom JS in the toolbar or the row menu (register a component instead); one level
of grouped headers, no column resizing or dragging columns into another order; a row dialog is always lazy (no static
content per row); batch actions are actions only (they can still take a `form()`), they open no dialog; no
`header()` / `footer()` area on a Grid (put the Grid in a `Page` with widgets around it); no `setActionClass()`
(row actions are the ⋯ menu plus `exposed()`).

## 指標卡 (metric cards)

A `Page` can hold statistic cards: a figure (`StatCard`) or a chart (`LineCard`, `BarCard`, `DonutCard`, `RadialCard`),
each with an optional range switch (「統計區間」, e.g. 近 7 天 / 近 30 天 / 近一年). Switching a range asks the page's own URL
for that one card; the other cards, the Grid and the forms on the page stay as they are. The workbench demos: the home
page (`DashboardController`: four `StatCard`s, `LineCard` 每週營收, `DonutCard` 訂單狀態 and `BarCard` 分類營收) and
**指標卡** (`MetricsShowcaseController`: every kind, six ranged cards, two of them in the tabs of a `Tabs` (one in the second tab), a
class-based card, `RadialCard`s with one and three rings, a card that fails on purpose and the orders Grid below).

### Declaring a card

```php
use Brume\Metrics\{LineCard, StatCard};

Route::brumePage('metrics', MetricsController::class)->name('brume.metrics');   // or Route::get without a Grid

Page::make('報表')->row(fn (Row $row) => $row
    ->column(3, StatCard::make('new-members', '新會員')
        ->ranges(['7' => '近 7 天', '30' => '近 30 天', '365' => '近一年'], '7')
        ->format(['style' => 'decimal'])
        ->hint('第一次下單的客戶')
        ->data(fn (?string $range) => StatCard::values(
            value: Member::where('created_at', '>', now()->subDays((int) $range))->count(),
            delta: 0.124,                 // vs the range before: 0.124 = +12.4%
            trend: [3, 5, 4, 8],          // optional sparkline, oldest first
        )))
    ->column(9, LineCard::make('revenue', '營收')
        ->ranges(['30' => '近 30 天', '365' => '近一年'], '30')
        ->xKey('date')->xType('time')
        ->series([['key' => 'revenue', 'label' => '營收']])
        ->valueFormat(['style' => 'currency', 'currency' => 'TWD', 'maximumFractionDigits' => 0])
        ->data(fn (?string $range) => Order::revenuePerDay((int) $range))));   // [['date' => '2026-10-01', 'revenue' => 1200], ...]
```

- **`make(string $key, string $title)`**: the key may use `a-z`, `0-9` and `-` only and is unique within the page (cards
  in Tabs, Cards and nested Rows included). It is the name in the URL and the one a switch asks for.
- **`ranges(array $options, string|int $default)`**: value => label, at least two, the default among the values. PHP
  turns a key like `'7'` into the int `7`; Brume treats every range value as a string (`'7'`, `'30'`), in the schema, in
  the URL and in what the closure receives. Labels are text, never HTML. Without `ranges()` the card has no selector.
- **`data(Closure $resolve)`**: `fn (?string $range)` returns the card's data (`null` on a card without ranges). A card
  without ranges may declare its figure instead: `StatCard::make('stock', '庫存')->value(1234)->delta(-0.05, '上月')->trend([...])`.
- Settings (`format`, `valueFormat`, `series`, `height`, ...) are methods on the card and stay the same for every range;
  only the data changes. `description()` and `hint()` (a footer line) work as on a `Card`.

| Card | The closure returns | Settings |
| --- | --- | --- |
| `StatCard` | `StatCard::values(value, delta, trend)`, or `['value' => …, 'delta' => ['value' => …, 'period' => '上月', 'good' => 'up'\|'down'\|'none'], 'trend' => [...]]` | `format()` (Intl options of the figure) |
| `LineCard` | rows: `[['date' => '2026-10-01', 'revenue' => 1200], ...]` | `xKey()`, `xType('time'\|'category')`, `series()`, `area()`, `curve()`, `includeZero()`, `xFormat()`, `valueFormat()`, `axisFormat()`, `height()`, `emptyMessage()` |
| `BarCard` | rows: `[['category' => '服飾', 'revenue' => 33110], ...]` | `categoryKey()`, `series()`, `orientation('horizontal')`, `layout('stacked')`, `valueFormat()`, `axisFormat()`, `height()`, `emptyMessage()` |
| `DonutCard` | slices: `[['label' => '已付款', 'value' => 12], ...]` (optional `key`, `color`) | `centerLabel()`, `maxSlices()`, `valueFormat()`, `size()`, `emptyMessage()` |
| `RadialCard` | 1 to 4 rings: `[['label' => '達成率', 'value' => 72], ...]` (optional `max`, default 100); one ring shows its percentage in the middle | `valueFormat()`, `height()` |

Numbers may be ints, floats or numeric strings (a database `SUM` often is one); `NAN`, `INF` and anything else are an
error (see [Errors](#errors)). A `series` entry is `['key' => row key, 'label' => legend text]`, optionally
`'color' => n` (palette slot, 1-based).

### Class-based cards

A card used on several pages can be a class: the key, the title and the ranges are properties, the data is
`resolve()`. It behaves exactly like the closure form.

```php
use Brume\Metrics\StatCard;

class NewMembers extends StatCard
{
    protected string $key = 'new-members';

    protected string $title = '新會員';

    protected array $ranges = ['7' => '近 7 天', '30' => '近 30 天'];

    protected ?string $defaultRange = '7';      // ?string, as in the base class (a plain `string` is a PHP error)

    protected function resolve(?string $range): mixed
    {
        return StatCard::values(value: Member::where('created_at', '>', now()->subDays((int) $range))->count());
    }
}

$row->column(3, NewMembers::make());
```

The workbench's `Workbench\App\Metrics\NewCustomersCard` is one.

### The URL

The selected range is the query parameter `metric[<key>]=<range>`, e.g. `/admin/metrics?metric[new-members]=30`; the
default range is left out. A switch replaces the address (no history entry: Back leaves the page) and keeps the other
parameters and the hash, so a reload or a copied link shows the same ranges, and a Grid on the same page keeps its
search, filters, sort and page. The Grid's own visits (paging, sorting, filtering, the redirect from a page past the
last one) keep `metric[...]` too. A hand-edited value (an unknown key or range, `?metric=7`, `metric[key][]=…`) is
ignored: the card shows its default range, the page never fails. After a switch, a full page reload may add one history
entry (the browser or Inertia re-encodes the brackets in the query); Back to an entry whose address names a range
asks for the card at that range, like a switch. If that request fails, the card keeps the range it has and shows the
error toast, and the address still names the other range until the next switch.

The switch itself is `GET <page URL>?metric[<key>]=<range>` with the header `X-Brume-Metric: <key>`; `Page::toResponse()`
answers `{ schemaVersion, node }` with the card's node at that range. A key the page does not have, or a card without
ranges, answers 404; a range the card does not offer, 422; a closure that throws, or a declaration error on the page
(a key used twice), 500 (reported). Page responses carry
`Vary: X-Brume-Metric`. The route's middleware applies as for the page; a logged-out switch gets a JSON 401. On a failed
switch (any of these, a timeout, a network error or an answer that is not the card) the card goes back to its previous
range and data and a toast says what happened; the address is not touched. Only the last of several quick switches is
shown. The selector is keyboard-operable and the card is `aria-busy` while it switches.

### Put the queries inside the closure

A switch runs the controller action to build the page, then calls **only the asked card's closure** (no other card,
no Grid query, no form). Whatever the action computes outside the closures runs on every switch:

```php
// Every switch runs this query, whichever card was switched.
$members = Member::count();
StatCard::make('members', '會員')->value($members);

// Only a switch of this card (and a page load) runs it.
StatCard::make('members', '會員')->ranges($ranges, '30')->data(fn (?string $range) => StatCard::values(Member::since($range)->count()));
```

Other widgets on the page (a `Table`, an `Alert` whose text comes from a query) are built on every switch as well; when
that is expensive and outside every card, skip it for a switch with `if (! request()->hasHeader(\Brume\Metrics\Metric::HEADER)) { ... }`.

**Grid paging recomputes every card.** A Grid visit on the same page (paging, sorting, searching, filtering) reloads the
whole page schema, so every card's closure runs again, each at the range the URL asks. Keep heavy cards and a busy Grid
on separate pages, or cache what the closures compute.

### Errors

A closure that throws, or returns data of the wrong shape (a `StatCard` without `value`, a non-numeric string, `NAN` or
`INF`, a row that is not an array, five rings), fails **only that card**: it shows 「資料載入失敗」 at its usual height,
the rest of the page renders, and the exception goes to `report()`. No message reaches the page, even with `APP_DEBUG`
on; read the log. A ranged card in the error state still has its selector, and a successful switch restores it. The
指標卡 demo's 「退款率（錯誤示範）」 card throws on purpose.

Declaration mistakes throw a `LogicException` naming the page title and the key: a key with other characters or used
twice (two Tabs included), a default range that is not an option, a single option, a ranged card without a closure,
a `LineCard` without `xKey()` or `series()`, a `BarCard` without `categoryKey()`.

**Where cards may go.** Metric cards belong to a `Page`: its rows and columns, `Card`s and `Tabs` (a card in a tab that
is not shown yet works once the tab opens, switching included). **A ranged card may not sit in a `Modal` (static
`body()` or `lazy()`) or in lazy fragment content**, because a switch asks the page URL, not the fragment's; a card
without ranges is fine there. Metric cards are not for Grid or Form pages, nor for a `Dashboard`.

### Coming from Dcat

| Dcat | Brume |
| --- | --- |
| `Dcat\Admin\Widgets\Metrics\Card` / `Line` | `StatCard` (figure, change, sparkline) or `LineCard` |
| `Bar`, `Donut` | `BarCard`, `DonutCard` |
| `RadialBar`, `Round`, `SingleRound` | `RadialCard` (one to four rings) |
| `dropdown([...])` and `handle(Request $request)` reading `$request->get('option')` | `ranges([...], $default)` and `data(fn (?string $range) => ...)` |
| a card subclass with `init()` and `handle()` | a class with `$key`, `$title`, `$ranges`, `$defaultRange` and `resolve()` |

What is different: a card returns data, never HTML or chart options; the selected range is in the page URL; a switch
calls the page route with a header instead of a separate metrics route; there is no per-card JavaScript.

## Permissions

Brume has super admins, roles and a permission catalog built from your routes. Nothing needs to be
declared for the common case: a resource or Grid you register is in the catalog, a role is a set of
its permission names, and a user may use a page only when one of their roles holds the names that
page needs.

### Super admins, roles and the two built-in pages

- A **super admin** (`is_super`) may use every page and action Brume knows about, and may manage the other
  admins. The first account `brume:install` (or `php artisan brume:user`) creates is a super admin;
  `php artisan brume:user someone --super` makes more.
- Everyone else gets permissions through **roles**. The sidebar group 「系統管理」 has two built-in
  pages: 管理員 (`/auth/users`: accounts, avatar, password, roles, the 超級管理員 switch, 停用／啟用) and
  角色 (`/auth/roles`: a name, a code and the permission matrix, one fieldset per resource with a
  「全選」 box and one checkbox per ability; ticking any ability also ticks 「檢視」).
- A **disabled** admin is signed out on the very next request (a page redirects to the login, an
  XHR gets a JSON 401) and cannot sign in again.
- The pages protect themselves: nobody can disable or un-super themselves, the last active super
  admin cannot be disabled or un-supered, and editing your own role is refused. An editor who is
  not a super admin can give a role only the permissions they hold themselves; names they lack are kept as
  the role has them and a forged request adding one is ignored. Deleting a role in use is allowed
  after the confirm; its members simply lose it. Permission names the catalog no longer knows are
  ignored by every check, hidden in the matrix and dropped the next time the role is saved. Saving a
  role also stores `<key>.view` for every key it grants any ability on, so no role ends up holding an
  ability without view.

**Upgrading.** The migration marks every existing admin as a super admin, so an installed project
behaves exactly as before until you create roles. No migration leaves a project without an active
super admin.

Your published `config/brume.php` keeps its own `auth` array (Laravel merges only the top-level
keys of a package config). Without `auth.role_model` Brume uses `Brume\Models\Role`; add the key
only to use a role model of your own. The menu needs nothing by hand: `php artisan migrate`
imports your `menu` config into the menu table and adds the package pages (管理員, 角色, 選單)
under 系統管理, see [Menu](#menu).

The role migration creates `brume_role_user.user_id` with `foreignId()` (an unsigned big integer).
If your admin model's table uses UUID or ULID keys (`brume.auth.model` other than Brume's `User`),
publish the migrations (`php artisan vendor:publish --tag=brume-migrations`) and change that column
(`foreignUuid()` / `foreignUlid()`) before migrating.

### Keys and abilities

Every resource, `Route::brumeGrid` and `Route::brumePage` has a **key** and abilities: `brumeResource` gets all five built-ins, while `brumeGrid` and `brumePage` get only `view` plus whatever `->abilities([...])` lists.
The key is the route URI relative to the Brume prefix, `{parameter}` segments dropped, `/` turned
into `.`, lower case: `orders` -> `orders`, `product-categories` -> `product-categories`,
`reports/sales` -> `reports.sales`. A permission name is `<key>.<ability>`: `orders.view`. The
built-in abilities are, in this order, `view` 檢視, `create` 新增, `update` 修改, `delete` 刪除 and
`export` 匯出. Two routes that derive the same key (without an explicit shared `permissionKey()`)
raise a `LogicException` naming both URIs when the catalog is built. Keys starting with `brume.`
belong to the package (`brume.users`, `brume.roles`, `brume.menu`).

| Request | Needs |
|---|---|
| The list page and every endpoint of the resource, Grid or page (options, fragments, metrics) | `<key>.view` |
| Create page, store, quick create, a new-record upload | `view` + `create` |
| Edit page, update, inline cell edit, reorder, upload on an existing record | `view` + `update` |
| An action | `view` + the action's own `permission()`, or `update` when it has none (`DeleteAction`: `delete`; 新增子項: `create`) |
| Export | `view` + `export` |

Every endpoint also requires `<key>.view`: a role with `orders.refund` but not `orders.view` cannot
open the list or call the refund endpoint.

### Modifiers

All of them apply to the routes a registrar made, so chain them on `brumeResource`, `brumeGrid` or `brumePage`:

```php
Route::brumeResource('orders', OrderController::class)
    ->permissionKey('sales.orders')      // merge into another key instead of the derived one
    ->label('訂單')                        // the matrix fieldset legend (a translation key such as `brume::menu.users` works too)
    ->permissions(['refund' => '退款']);   // custom abilities, listed after the built-in ones

Route::brumeGrid('reports', ReportController::class)->abilities(['export']); // brumeGrid / brumePage: which abilities beyond view
```

`->menu(false)` keeps a page out of the menu editor's 頁面 list (see [Menu](#menu)); it does not
hide anything from a menu that already points at it, and it does not change who may open the route.

The same custom ability can be declared on the controller, which keeps it next to the action that uses it:

```php
use Brume\Permissions\Permission;

#[Permission('refund', '退款')]
class OrderController extends Resource { /* ... */ }
```

### `permission()` on actions, buttons, columns and widgets

`permission('refund')` is a **relative** name: the route's key goes in front (`orders.refund` on
the orders page). A name with a dot, `permission('reports.export')`, is **absolute**. The method exists on Grid
actions, editable columns, and the page and toolbar widgets `Button`, `Modal`, `DialogForm`,
`DialogTable` and `Dropdown`:

```php
$grid->rowActions(Action::make('refund', '退款')->permission('refund')->handle(...));
$grid->column('status', '狀態')->editable(Editor::select($statuses))->permission('update');
Button::make('查看報表', '/reports')->permission('reports.view');
```

What the user may not use is **left out of the schema** (action, button, dropdown item, editable
column, 「新增」, export), and the endpoint refuses it with 403 as well; a request that skips the UI
gets nothing. An editable column the user may not edit stays in the list, read-only: a `switch` shows
its on/off labels (開啟／關閉 unless you gave `onLabel` / `offLabel`), a `switchGroup` the labels that are
on, and a `select`, `radio` or `checkbox` editor its option labels, unless the column has a display of
its own. After saving a form, 「繼續編輯」 is offered only with `update` and 「再新增」 only with `create`. A name you declare yourself must be in the catalog: in `local` and `testing` an unknown
name throws a `LogicException` (in Traditional Chinese) naming the route URI and the name; elsewhere it is
reported and denied for everybody. A Grid action with no `permission()` follows the table above.

### Plain routes are super-only by default

A route that is not a resource, Grid or page (`Route::get('reports', ...)` in your project route
file) has no key, so only super admins may open it. Mark it to let roles in:

```php
Route::get('reports', ReportController::class)->permissionKey('reports')->label('報表');   // needs reports.view
Route::post('reports/export', ...)->brumePermission('reports.export');                   // needs reports.view + reports.export
```

A plain route with `permissionKey()` adds `<key>.view` to the catalog; `brumePermission('key.ability')`
adds that ability too when it is one of the five built-ins (and needs `view`, like every other endpoint). A
custom ability (`reports.refresh`) is not created by a plain route, because it has no label there: declare it with
`#[Permission]` on a controller or `->permissions([...])` on a resource, Grid or page registered under the same key,
or the name is not in the catalog and `brumePermission()` throws in `local`/`testing`.

The macro is `brumePermission()`, not `permission()`, because spatie/laravel-permission registers a `permission`
Route macro. Brume also registers `permissionKey()` and `label()` on routes; if another package registered a Route
macro with one of those names first, Brume's service provider throws a `LogicException` naming the macro instead
of one silently replacing the other (a package that registers it after Brume cannot be detected).

Things to watch on plain routes and endpoints:

- **A write route marked only with `permissionKey()` needs only `<key>.view`.** `permissionKey()` works for any
  HTTP verb, so a `POST`, `PUT` or `DELETE` route marked with it alone is open to every role that may view the
  page. Mark writes with the ability they need: `->brumePermission('reports.update')`, `'reports.delete'` and so on.
- **A form's `options` endpoint needs only `view`.** A remote select or picker's source therefore answers every
  role that may open the page, even one that may not save the form: do not point a remote source at related
  records a view-only role should not see, or check the user in the source yourself.
- **List `brume.authorize` directly on the route or group.** The menu filter finds what a route checks by looking
  for that middleware alias on the route; hidden inside a middleware group of your own (`'admin' => [...,
  'brume.authorize']`) it still guards the requests, but the menu cannot see it: a page item then needs only
  `<key>.view`, a link only its own 「需要的權限」, and a link without one shows to everyone. The Brume home `/` is open to every signed-in
user; Brume's own login, logout, upload preview, captcha, geocode and not-found routes are not
subject to these checks. To change the home page use `config('brume.home')`: a host route that
redefines `GET /` is an ordinary plain route and is super-only unless you mark it.

Routes registered by the host **outside** the Brume project route group (a `brumeGrid` or `brumePage`
of your own) must add the middleware themselves: `->middleware(['brume.auth', 'brume.authorize'])`.
`brumeResource` adds both on its own. A page served behind a different guard without `brume.authorize`
shows every button, while its endpoints answer 403, and the menu checks only a page item's `<key>.view`
and a link's own permission for it.

### The Gate

Brume registers a `Gate::before`, so `$user->can('orders.refund')`, `@can` and `Gate::allows()`
in your own code use the same rules, for any user that is an instance of `config('brume.auth.model')`:

- A **disabled** user is denied everything, project gates included.
- A name **in the catalog**: super admins are allowed; everyone else only through a role.
- A name **not in the catalog** (your own `refund` policy, `viewAny`): Brume returns `null` for
  everyone, super admins included, so your own gates, policies and `Gate::define` run as usual.
  Super admins do **not** bypass your project's gates.

Roles are read from the database on each request, so changing a role or disabling a user takes effect on that user's next request.
The menu leaves out items the user may not open, and a group with nothing left (see [Menu](#menu) for the rules).

```php
// A policy or a Blade view in your own code:
abort_unless($request->user('brume')->can('orders.refund'), 403);
```

Two Laravel tools still work next to this: `->middleware('can:viewAny,App\Models\Order')` on the
route, and declaring only what a request may use (`if ($request->user()->can('refund', Order::class)) { ... }`
before adding an action or an editable column).

## Menu

The sidebar and the top menu are read from the `brume_menu` table, and super admins (or anyone given
the `brume.menu` permission) edit it at 系統管理 → 選單 (`/admin/auth/menu`). The table is the
source of truth; `config('brume.menu')` is only the first seed.

```bash
php artisan migrate                    # creates brume_menu and imports the config menu once
php artisan brume:menu-import          # imports it again (refuses when the table already has rows)
php artisan brume:menu-import --force  # replaces what is stored with the config menu
```

The import keeps your config order, titles (translation keys such as `brume::menu.users` stay
keys and follow the locale) and icons, and appends the package pages under 系統管理 when your
config lacks them. A path that is a listed page becomes a 頁面; a url with a query string or a
fragment (`/orders?status=pending`), or an `http(s)://` url, stays a 連結 exactly as written. A
third-level item is skipped, a group's own `url` is ignored, and an entry that is not an array is
skipped, each with a warning: `brume:menu-import` prints the warnings, and the migration writes them
(and a failed import) to the log. Until the migration has run, when the table cannot be read, or
when it is empty (an import that failed), Brume falls back to the config menu, so an upgrade never
shows an empty sidebar or answers 500.

### Page, link and group

| Type | Points at | Shown to |
|---|---|---|
| 頁面 (`page`) | a page Brume lists: the list page of a resource, grid or `brumePage`, or a plain route that declares a `permissionKey()` | users who pass `<key>.view` and everything `brume.authorize` checks on its route, such as a `brumePermission()` ability (super admins always), while the page still exists |
| 連結 (`link`) | an `http(s)://` url or a path starting with a single `/` | for a path: whoever may open that route (an unmarked plain route stays super-only), and with 「需要的權限」 only those who also hold it. For an external url: everyone, or with 「需要的權限」 those who hold it |
| 群組 (`group`) | nothing; it holds items | users who can see at least one of its items |

The menu has two levels: a group is only ever at the top, and a page or link sits at the top or
inside a group. The editor enforces it on save and on drag (a refused move is undone with a
message). A disabled item (停用) is hidden from everyone, and so are the items inside a disabled
group. A group that still has items cannot be deleted. A page whose route was removed or
renamed disappears from the menu and shows 「頁面不存在」 in the editor until you point it at
another page. Links refuse `javascript:`, `data:` and `//host` urls, and a stored row with such a
url (edited in the database by hand) is left out of the menu.

### Keeping a page out of the 頁面 list

`->menu(false)` on `brumeResource`, `brumeGrid` or `brumePage` leaves the route out of the list,
which suits a helper resource that is only opened from a dialog or an embedded form. Plain
`Route::get` routes with a `permissionKey()` are listed, and have no `menu(false)`. When several
listable routes share one permission key the first registered wins the list; give the later ones
`->menu(false)` where they can, or link to them instead.

```php
Route::brumeResource('category-entries', CategoryEntryController::class)->menu(false);
```

### Upgrading

Run `php artisan migrate`. An existing install shows the same menu as before, plus 選單 under
系統管理. A published `config/brume.php` whose menu lacked 系統管理 gets one appended at the end,
holding 管理員, 角色 and 選單 (shown to super admins only until a role is granted them). You no
longer add 系統管理 to a published `config/brume.php` by hand. Afterwards edit the
menu in the admin; to throw those edits away and start from the config again, run
`php artisan brume:menu-import --force`.

## Operation log

Brume writes one row to `brume_operation_logs` for every write that goes through it, and super admins
(or anyone given the `brume.logs` permission) read them at 系統管理 → 操作紀錄 (`/admin/auth/logs`).
The page lists the newest first, filters by 帳號, 時間, 資源 and 事件 (資源 appears once a row has
one), and opens 修改內容 in a dialog. It is read only: rows cannot be edited, deleted or exported
from the admin.

### What is logged

| Event | When | `record_key` | `changes` |
|---|---|---|---|
| `login`, `login_failed`, `logout` | signing in and out; `login_failed` keeps the username that was tried | null | null |
| `create`, `update` | a form save (page, modal or embedded form) | the record's key | the changed fields |
| `quick_create` | the grid's quick create row | the new record's key | the changed fields |
| `cell` | an inline cell edit | the record's key | the one field |
| `delete` | a row or batch delete | the keys really deleted, joined with `,` | null |
| `action` | a row, batch or tool action | the keys it ran on (null for a tool action) | `{"action": "<key>", "input": {…}}` |
| `reorder` | a drag-to-order save | a move of one row (an undo too): the moved row's key; a whole-list save: null | null |
| `export` | an xlsx export | null | `{"scope": "all\|page\|selected", "filters": {…}, "search": "…", "count": 12}` |

Each row also keeps the user's id and a snapshot of the username (still readable after the account is
renamed or removed), the catalog key of the page (`resource`, e.g. `orders`), the permission the write
was checked against (`permission`, e.g. `orders.update` or `orders.refund`), the IP and the user agent.

The field changes are `{"<field name>": {"old": …, "new": …}}`, keyed by the `name` the form
declares, with only the fields whose value changed. On `create` every `old` is `null`. A save that
changes nothing writes no row. An action's `input` is left out when the action has no form; an
export leaves `search` out when nothing was searched.

A field with a dotted name, such as one inside `embeds()`, is logged under its first segment: a change to
`meta.host` is the key `meta`, and its `old` and `new` hold the whole embedded object (`{"host": …, "pin": …}`),
not one key per nested field.

What is **not** logged:

- page views, opening a form, filtering or searching a list;
- writes that do not go through Brume: your own controllers, jobs, `tinker`, a seeder, or SQL. Log them with
  `Brume::log()` (below);
- changes made inside a form's `saved` hook: `changes` is taken before it runs;
- an export the client cancels by disconnecting may write no row;
- a cancelled save (`Feedback` from a hook), a validation error, a 403 or a 404 writes nothing.

Rows are written after the operation's transaction commits. A failing log write (a missing table, a
database error) never fails or rolls back the operation: the error goes to `report()` and the request
answers as usual.

### Host notifications and retry keys

Register a listener for `Brume\OperationLog\OperationObserved` in your application's service
provider. Its public properties are `operationId` (an opaque digest), `event`, `status`,
`profile`, `actorId`, `resource`, `target` and `count`. It excludes request data, changed values,
record keys, raw retry keys and exception details. The batch count is the number of affected
keys on success and the number of validated IDs on a failed attempt. Completed exports report
the number of rows written.

```php
use Brume\OperationLog\OperationObserved;
use Illuminate\Support\Facades\Event;

Event::listen(OperationObserved::class, function (OperationObserved $notice) {
    // Aggregate by event and outcome without serializing a request or a model.
    logger()->info('brume.operation', [
        'id' => $notice->operationId,
        'event' => $notice->event,
        'status' => $notice->status,
        'count' => $notice->count,
    ]);
});
```

- `committed` follows the outermost commit. A savepoint release alone sends nothing.
  A secondary model connection defers the log write until its own transaction commits.
- `failed` covers rejected input, refused actions, failed sign-ins and interrupted exports.
  An interrupted spreadsheet can contain an error row, but it gets no successful export log.
- `rolled_back` covers a cancelled form, a transaction interrupted by a hook or batch
  handler, and a recorded operation whose enclosing transaction rolled back.

These notifications cover operations reaching Brume's handlers. Earlier middleware rejections,
page views and unchanged saves have no notification. Delivery is synchronous and best effort.
Listener failures are reported independently of the write. Disabling `brume.operation_log.enabled`
also disables notifications. Failed and rolled-back business writes leave no success row.
The separate `login_failed` audit entry remains available.

Run `php artisan migrate` before enabling retry keys. The additive migration leaves existing
rows intact and adds a nullable unique `operation_id`. Unkeyed writes still work on the previous
schema. Set `$request->attributes->set('brume.operation_id', $trustedId)` in trusted middleware,
or pass `'operation_id' => $trustedId` to `Brume::log()` for a custom operation. Only reuse a
non-empty key for retries of the same operation. Never copy an unchecked header or form value.
The digest includes profile, actor, event, resource, target, scope and the sorted record keys.
New creates omit their generated database ID. Use `scope` to distinguish custom suboperations.

A repeated key produces one stored row and one commit notification across workers sharing
the log table. Failed attempts may be observed again. Pruning a row releases its retry key.
Without a key each call is independent. Deduplication applies to logging only. A business
handler that needs exactly-once effects must enforce its own idempotency.

### Masking

These values are stored as the string `"***"`, so the clear text never reaches the table:

- a form field whose type is `password` (filled in, it logs `{"old": "***", "new": "***"}`; left empty, it is
  unchanged and not logged), whatever its name, including one inside `embeds()`, a repeater or relation row
  (at any depth) and an action's input form;
- any key, at any depth of `changes` (repeater rows, action input), whose name contains `password`, `token` or
  `secret`, in any case;
- keys named `apiKey`, `authorization`, `cookie` and `set-cookie`, ignoring case, underscores and
  hyphens. Nested JSON objects in custom changes are checked too;
- any key listed in `operation_log.mask`, matched by exact name at any depth.

```php
// config/brume.php
'operation_log' => [
    'mask' => ['national_id', 'bank_account'],
],
```

### Configuration

```php
'operation_log' => [
    'enabled' => true,          // false writes nothing; rows already written stay listed
    'retention_days' => 180,    // null or 0 keeps rows forever
    'mask' => [],               // extra key names stored as "***"
    'schedule_prune' => true,   // false leaves model:prune to your own schedule
],
```

Old rows are removed by Laravel's `model:prune`, which Brume schedules daily for
`Brume\Models\OperationLog`. The schedule only runs when your project runs the scheduler
(`* * * * * php artisan schedule:run` in cron, or `php artisan schedule:work`); without it rows are
never pruned. With `schedule_prune` off, schedule it yourself:

```php
Schedule::command('model:prune', ['--model' => [\Brume\Models\OperationLog::class]])->daily();
```

### Logging your own writes: `Brume::log()`

A write your own code makes is not seen by Brume. Record it with `Brume::log(event, context)`; the user, IP
and user agent come from the current request, `changes` is masked the same way, and a failure is
reported, never thrown.

```php
use Brume\Facades\Brume;

public function approve(Invoice $invoice)
{
    $before = $invoice->status;
    $invoice->update(['status' => 'approved']);

    Brume::log('invoice_approved', [
        'resource' => 'invoices',
        'permission' => 'invoices.approve',
        'record_key' => $invoice->getKey(),           // or a list of keys
        'changes' => ['status' => ['old' => $before, 'new' => 'approved']],
    ]);

    return back();
}
```

The event is any string up to 32 characters. Brume's own events show translated in the list and the 事件
filter; a project's own event shows as written. Every context key is optional; pass `user` (or
`username`) to log for someone other than the signed-in user.

### Upgrading

Run `php artisan migrate`. It creates `brume_operation_logs`, and an install whose `brume_menu` already
has rows gains 操作紀錄 under 系統管理 (once; migrating again or `brume:menu-import --force` does not
duplicate it). Until the migration has run, logging reports the missing table once per process and every
request still succeeds.

That migration appends every package page (`brume.*`: 管理員, 角色, 選單, 操作紀錄) that no menu item
targets yet, not only 操作紀錄, as the last children of 系統管理. So a package page an admin deleted from
the menu comes back once; one that was only disabled is still there and stays hidden. If the 系統管理
group was renamed, a new 系統管理 group is created at the end of the menu for them.

`Brume\Form\FormSaver` is internal, not an extension point: `save()` gained an optional 4th parameter
(`?string $event`), so a subclass overriding `save()` must add it.

## Settings page

系統管理 → 設定 (`/admin/auth/settings`) lets an admin change the admin's name, logo, accent colour and menu
position without a deploy, and holds any settings your project declares. Values live in the `brume_settings`
table on the default connection, one row per key.

### Built-in keys

| Key | Field | Overrides | Accepted |
|---|---|---|---|
| `brume.name` | 後台名稱 | `brume.name` | up to 60 characters; empty uses the config |
| `brume.logo` | Logo | (none) | png, jpeg or webp, up to 1 MB |
| `brume.accent` | 主色 | `brume.layout.accent` | `#rgb` or `#rrggbb`, dark enough for white text |
| `brume.menu_position` | 選單位置 | `brume.layout.menu_position` | `side` (側邊), `top` (上方), or 依設定檔 (clears the value) |

The sidebar, the top menu and the login page read the stored value and fall back to the config. A stored value
Brume cannot use (an accent that is not a hex colour, an unknown menu position, a logo whose file is gone)
is ignored: the page renders with the config value and one warning per request goes to the log.

With nothing stored, the page shows the config values in effect without filling them in: 後台名稱 and 主色 show
them as placeholders, and 選單位置 selects 依設定檔（側邊） (the config's position in brackets). Clearing a field, or
choosing 依設定檔, clears the stored value, so the admin follows the config again.

The logo is stored on `brume.uploads.disk` under `brume/settings`, so that disk must be publicly reachable
(`php artisan storage:link` for the default `public` disk). Replacing or clearing it deletes the old file. SVG is
not accepted, because an SVG can carry script. The logo shows at the top of the sidebar (or left of the top
menu) and above the login form. While a logo is stored, every admin page and the login page check that its file
still exists: a stat on a local disk, but one remote request per page on an S3-like disk.

### Permissions

The page has the key `brume.settings` with two abilities: `view` (檢視) shows the form read only, with no 儲存
button, and `update` (修改) may save it and upload a logo. A request to save without `update` gets a 403. Super admins have both.
Every save writes one `update` row to the [operation log](#operation-log), resource `brume.settings`, with the
changed keys only and the usual masking.

### Reading a setting: `Brume::setting()`

```php
use Brume\Facades\Brume;

$phone = Brume::setting('shop.phone');               // null when not stored
$open = Brume::setting('shop.open', true);           // the default when missing, null or ''
$all = Brume::settings();                            // ['brume.name' => '…', 'shop.phone' => '…', …]
```

`Brume::setting()` returns the default when the key is not stored or its value is `null` or `''`. Reading
never throws: before `php artisan migrate` has created the table, or when the database read fails, you get the
default. When only the cache store fails, the values are read from the database.

### Your own settings: `Brume::settingsForm()`

Add sections in a service provider's `boot()`. Each section becomes a tab after the built-in 後台 tab (with no
sections of your own, the page has no tabs). Field names are the setting keys:

```php
use Brume\Facades\Brume;
use Brume\Form\Form;

public function boot(): void
{
    Brume::settingsForm(fn (Form $form) => $form->section('商店', function (Form $form) {
        $form->text('shop.phone', '客服電話')->rules('nullable|max:20');
        $form->switch('shop.open', '接受訂單')->default(true);
    }));
}
```

For a key that was never stored, the page shows the field's `default()`, while `Brume::setting()` returns the default
you pass it. **Keep the two in agreement**: above, the shop is open (`Brume::setting('shop.open', true)`), so the
switch defaults to on. With no `default(true)` the page would show 接受訂單 off while orders are still accepted.

- Any form field works, with its rules, defaults and uploads. A key with dots is stored whole (`shop.phone`);
  an array value (a multiple select, for example) is stored as one JSON value under its key.
- Keys starting with `brume.` are reserved for the built-in settings: declaring one throws a `LogicException`.
- `settingsForm()` may be called many times; the sections appear in call order.
- A save writes only the keys the form declares. A key whose field you later remove keeps its stored row, so
  `Brume::setting()` still returns it until you delete the row.

### Caching

All settings are read in one query and cached under the key `brume:settings:v1` in the store named by
`brume.settings.cache_store` (null, the default, uses the app's default store). Within a request they are read
once. A save forgets the cache, so every server sharing the cache store sees the new values on its next
request; the cached copy also expires after an hour.

```php
'settings' => [
    'cache_store' => null,   // e.g. 'redis'
],
```

### Do not store secrets here

Settings are stored as plain JSON, readable by anyone with `brume.settings.view` and by anything that reads the
database or the cache. Keep API keys, passwords and tokens in `.env` and config, not in a settings field. (A
`password` field's value is masked in the operation log, but it is still stored in clear text.)

### Upgrading

Run `php artisan migrate`. It creates `brume_settings` and, when `brume_menu` already has rows, appends 設定
under 系統管理 (once), the same way 操作紀錄 was added. Until a role is given `brume.settings.view`, only super
admins see it. With nothing stored, the admin looks exactly as before: every value comes from the config.

**If `brume.auth.model` is your own class**, even one over the default `brume_users` table, add the
`Brume\Contracts\BrumeUser` contract and the `BrumeAccount` trait to it **before** you upgrade (see step 2 of
[Using your own accounts table](#using-your-own-accounts-table)). Brume now checks the model at boot, so without
them every artisan command fails, including the `package:discover` that `composer install` and `composer update` run.

## Using your own accounts table

By default admins live in Brume's own `brume_users` table. A project that already has an accounts table, for
example one `users` table shared by staff and customers, can sign admins in from it instead.

### Setup

1. **Use a separate guard over the shared table.** Keep `brume.auth.guard` at its default `brume` (or any guard
   name your storefront does not use): Brume registers a session guard of that name with its own provider. Do
   **not** point it at the storefront's guard (`web`): Brume signs out anyone it refuses, so a customer who
   opens `/admin` would be signed out of the shop too.

   ```php
   // config/brume.php
   'auth' => [
       'guard' => 'brume',
       'model' => App\Models\User::class,
       'table' => 'users',
       'username' => 'email',   // the column admins sign in with
   ],
   ```

   **Session lifetime.** Signing out of Brume or losing admin access invalidates the whole
   session by default, including a storefront login in the same session. If the storefront
   should stay signed in independently, add `'preserve_session_guards' => ['web']` under
   `brume.auth`. Only explicitly listed Laravel session guards other than the admin guard
   retain their login ID and existing password verification hash. The previous session is
   destroyed, its ID and CSRF token rotate, and all other session state is cleared. This
   option does not preserve custom login state, arbitrary session keys or shopping carts.
   Enable it only where each listed guard independently checks account access. Leave the
   default empty list when disabling an administrator should also end storefront access.

   Brume admission uses the configured account model. A storefront account in another model
   cannot inherit an administrator's role assignments merely by having the same numeric ID.
   Your host login and its application gates can remain separate. A shared model may consult
   a catalog ability in `canAccessBrume()` to decide admission. Brume checks admission at
   login and on subsequent admin requests.

2. **Add the trait and the contract to the model, before you upgrade.** Brume checks at boot that
   `brume.auth.model` implements `Brume\Contracts\BrumeUser`. Without it every artisan command fails, including
   the `package:discover` that `composer install` runs, so add these lines first:

   ```php
   use Brume\Contracts\BrumeUser;
   use Brume\Models\Concerns\BrumeAccount;
   use Illuminate\Database\Eloquent\Builder;

   class User extends Authenticatable implements BrumeUser
   {
       use BrumeAccount;

       // Who may sign in to the admin. Checked on every login and every request.
       public function canAccessBrume(): bool
       {
           return $this->is_staff;
       }

       // Which rows the 管理員 page, the commands and the last-super-admin checks see.
       public function scopeBrumeAccounts(Builder $query): void
       {
           $query->where('is_staff', true);
       }
   }
   ```

   On a shared table, override **both**: the trait's defaults let every row in. Keep them in agreement, so the
   scope holds exactly the rows `canAccessBrume()` allows. The trait reads `is_super` and `disabled_at`, the login
   from the `brume.auth.username` column (`brumeLogin()`), the display name from `name` (`brumeDisplayName()`,
   falling back to the login) and the avatar from `avatar` when the row has that column (`brumeAvatarUrl()`).
   Override any of these when your columns differ.

   Keep `is_super` and `disabled_at` out of the model's `$fillable` (or list them in `$guarded`). On a shared
   table, a storefront form that mass-assigns the request (an "edit profile" page, say) could otherwise set them.
   `canAccessBrume()` still keeps a customer out, so this is defence in depth.

3. **`brume.auth.username`.** Defaults to `username`. Set to `email`, the login page asks for an Email (an
   `email` input, validated as an email address). The login form still posts the field as `username`; Brume maps
   it to the configured column. The login throttle and the operation log use the same value. Any column other
   than `username` works only on your own table: `brume_users` has no `email` column, so `'username' => 'email'`
   with the default table fails with a SQL error on login and in `brume:user`.

4. **Migrate.** Create your accounts table **before** Brume's migrations run (`brume_role_user.user_id` has a
   foreign key to it), then run `php artisan migrate`. When `brume.auth.table` is not `brume_users`, Brume:
   - does not create `brume_users`, and a rollback never drops your table;
   - adds `is_super` and `disabled_at` to your table only when they are missing, and a rollback leaves them;
   - makes **no** row a super admin.

   Only integer `id` keys are supported. For UUID or ULID keys, publish the migrations and change
   `brume_role_user.user_id` as described under [Permissions](#permissions).

5. **Make a super admin.** `php artisan brume:user <login> --super` promotes an existing account, found by the
   `brume.auth.username` column. It refuses a row outside `scopeBrumeAccounts()` (a customer), and on your own
   table it never creates an account: create staff the way your project already does. The same `--super`
   promotion of an existing account also works with the default `brume_users` table.

### What changes in the admin

- A customer with the right password gets exactly the same message as a wrong password (「帳號或密碼不正確，請再試一次。」), and the
  attempt is logged as `login_failed`. A signed-in admin for whom `canAccessBrume()` turns false is signed out on
  the next request, like a disabled admin.
- 管理員 lists only the rows in `scopeBrumeAccounts()`. It has no 新增, and editing changes only 角色, 超級管理員
  and 停用: the name, login, password and avatar belong to your project and are never written. A customer's id
  gets a 404 there (edit, save, 停用／啟用).
- `php artisan brume:password <login>` finds the account by the login column, refuses customers, stores a
  hashed password (your model needs no `hashed` cast) and renews `remember_token` only when your table has that
  column.
- `brume:install` creates no admin on your own table; it tells you to run `brume:user <login> --super`.

### Upgrading

Brume's permission migration marks every existing account as a super admin only on `brume_users`. A project
that **already** ran Brume's migrations with `brume.auth.table` pointing at a shared table (a release before
this one) had every row of that table, customers included, marked `is_super`. Editing the migration cannot undo
that, so check it yourself:

```sql
SELECT id, email FROM users WHERE is_super = 1;
-- then keep only real staff, e.g.
UPDATE users SET is_super = 0 WHERE is_staff = 0;
```

## Multiple admin applications and extensions

See [多後台與擴充套件](docs/app-profiles-and-extensions.md) for process-level profiles,
the extension registry, versioned updates, rollback, automatic menu synchronization and uninstall.

## Detail pages and tree dialogs

Use HasDetail and ShowsDetail for scoped read-only pages. Use dialog(), searchable() and
remoteTree() to load options on demand. See [profiles and extensions](docs/app-profiles-and-extensions.md).
Search columns on remote selects can use Eloquent paths such as category.name.
The label and value still come from the local model.

## Development

    composer install
    composer test      # Pest (SQLite)
    BRUME_TEST_DB=mysql DB_PORT=3307 DB_PASSWORD=secret composer test   # the same suite on MySQL
    BRUME_TEST_DB=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=brume_test DB_USERNAME=postgres composer test
    composer lint      # Pint
    composer serve     # workbench at http://127.0.0.1:8100/admin

Use a disposable database for the MySQL and PostgreSQL suites. RefreshDatabase rebuilds
the schema. Supply `DB_PASSWORD` through your environment. PostgreSQL requires PHP's
`pdo_pgsql` and `pdo_sqlite` for the SQLite-specific fixtures. Scratch migrations and
physical commit tests use separately prefixed tables on the selected server. Run one
suite per database at a time.

### Workbench

The workbench is a demo admin (sign in as `admin` / `admin1234`) that runs the way a project
installed with `brume:install --frontend` does: its own frontend entry in
`workbench/resources/js/brume/` (`app.tsx` as in the stub, plus `components.ts` registering the
demo components) is built by Vite into the testbench skeleton's `public/build-brume`. You need
PHP and pnpm; `composer serve` (and `composer build`) installs `frontend/` with the frozen
lockfile, builds the workbench frontend (`composer build-frontend`, i.e.
`pnpm --dir frontend build:workbench`), recreates the SQLite database with seeded demo data and
serves it. After editing the workbench's `.tsx` files, run `composer build-frontend` and reload.

What's in it:

- **儀表板**: the built-in metric cards (`Brume\Metrics\StatCard`, `LineCard`, `DonutCard`,
  `BarCard`) fed from the seeded orders by `DashboardController`.
- **指標卡**: every kind of metric card with range switches over the seeded orders, a card that fails on purpose and
  the orders Grid below (`MetricsShowcaseController`, `Route::brumePage`; see [指標卡](#指標卡-metric-cards)).
- **訂單**: the phase-2 Grid set up like an everyday list (`OrderController`, `Route::brumeResource`)
  over 60 seeded orders: newest first (`defaultSort`), quick search on number and customer,
  sortable 金額 and 建立時間, filters (狀態 select, 分類 multipleSelect, 金額 and 建立時間 ranges,
  a remote 客戶 select), the 本月 scope and a 狀態 selector, the status as a `label()` edited
  inline with a select, 「標記出貨」 shown on paid rows, 「顯示訂單編號」 and 刪除 in the ⋯ menu,
  batch 標記出貨 and 刪除, and the Excel export. Create/edit open real modal forms; 客戶 is required
  (50 characters), with currency 金額, 狀態, 分類 and 備註. After saving choose list, edit or create.
  Open orders also have a 取消訂單 action requiring a reason; 快速新增 needs only 客戶 and 金額.
- **Grid 示範** (`/admin/grid-showcase`, `GridShowcaseController`): 60 seeded `showcase_items`
  with every display, every inline editor (`switch` and `switchGroup` included), all 11
  column-header filters, and panel filters for JSON arrays (tags and channels), a
  JSON path (`meta->color`), `group`, a remote select, `whereBetween`, `newline()` and
  `columns(2)`, plus a `hidden` filter (`?filter[owner_id]=2`). 負責人 is a relation column
  (`owner.name`), eager loaded with `with('owner')`. Its images and downloads come from
  `/admin/_demo/swatch/{color}.svg`, so it needs no network. Its real product form uses seven sections
  (基本資料, 銷售, 媒體, 其他欄位, 結構型欄位, Markdown 與地圖, 其他), so auto presentation opens a page with a contents navigation. It includes
  sortable gallery uploads with per-image links, a cover and documents, date range, nested meta,
  contacts and a hidden password. Featured name/SKU fields are readonly. Price uses two decimal
  places; date, currency and tags are also inline editors. Its 「Markdown 與地圖」 section demos `markdown` (with image
  upload) and `map` (Leaflet; the Google provider is not demoed, it needs a key); the e2e server answers the map
  search from a fixed fake geocoder (`BRUME_FAKE_GEOCODER=1`, set by `e2e/serve.sh`, not by `composer serve`, which
  would use the real Nominatim). Uploaded demo files use `brume_demo`
  (`public/uploads`, URL `/uploads`) and need no `storage:link`. The list itself shows the
  [列表工具](#列表工具-list-tools): 品名 and 上市日 stay put while it scrolls sideways (`fixColumns(1, 1)`), 售價 and 庫存
  sit under 銷售 and 評分 and 瀏覽數 under 人氣 (`combine()`, also in the Excel export), and the toolbar has a 常用檢視
  dropdown (two filter links and a 檢查缺貨 action), a link to 商品分類, 匯入庫存 (a `DialogForm` whose CSV of
  `貨號,庫存` lines sets the stock, `StockImportController`) and 匯入紀錄 (a `DialogTable` of the imports). Each row has
  an exposed 調整庫存 button, a small form on its own resource (`ShowcaseStockController`).
- **合作申請** (`/admin/partner-applications`, `PartnerApplicationController`): the step form demo (see
  [Step forms and drafts](#step-forms-and-drafts)) over three seeded applications (`PartnerApplicationSeeder`, two 企業
  and one 個人, every password `partner1234`). Four steps: 申請類型 (個人／企業, 名稱, Email), 公司資料 (企業 only;
  公司名稱 and an 8-digit 統一編號 that must be unique), 聯絡人與附件 (a 聯絡人 repeater and one 附件 upload) and 帳號設定
  (登入密碼 with a confirmation). Drafts are on.
- **元件展示**: every public brume-react component (buttons, inputs, Field, Card, EmptyState,
  Skeleton, DataTable + Pagination, Dialog, confirm, toasts, PageHeader, the charts; breadcrumbs
  come from the shell) in the real shell, as one registered component
  (`components/ComponentShowcase.tsx`). Its 圖表 section links to the dashboard.
- **系統管理 → 管理員 and 角色**: the built-in pages (see [Permissions](#permissions)); 管理員 lists the 38 seeded admins (the demo admin, 35 fake ones, and the `support` and `warehouse` demo roles' accounts).
- **商品, 商品分類, 滿額贈**: the phase-2 acceptance pages, rebuilt from a real Dcat admin with
  public declarations only (no option endpoints, temporary fields, relation-saving hooks or
  JS in PHP strings). `CatalogSeeder` seeds them deterministically:
  - **商品** (`/admin/products`, `ProductController`): 64 products `DEMO-001`…`DEMO-064`.
    `DEMO-003` and `DEMO-005` are ERP-synced, so their basic fields are read-only and the total
    limit cannot go below the sold count. Every tenth product is a preorder, and `DEMO-064` is a
    bundle of `DEMO-001` ×2 and `DEMO-002` ×1. The form has sections for the cover and a
    sortable gallery with links, preorder fields shown on demand, a remote category select declared with
    `depth('tree_depth')`, and purchase limits with the computed remaining quantity.
    商品介紹 holds the rich text fields: 商品說明 is an `editor()` styled by a made-up storefront
    stylesheet (`workbench/public/storefront/content.css`, served at `/storefront/...` because
    `testbench.yaml` links that folder into the skeleton's `public/` while `testbench serve` runs),
    with pasted images stored on `brume_demo`; `DEMO-001`, `DEMO-002` and `DEMO-005` carry a
    hand-written layout sample (nested layout blocks, lists, a table, local placeholder images, a
    YouTube embed, a link wrapping a card). 常見問題 is a JSON repeater whose required 回答 is an
    editor `withoutImages()` (seeded on `DEMO-001` and `DEMO-002`), and ERP 備註 is a read-only
    editor (filled on the ERP rows).
  - **商品分類** (`/admin/product-categories`, `ProductCategoryController`): 服飾 › 外套 and
    家居, listed depth-first (a stored `tree_path` gives the order) in the grid as a
    `tree('tree_depth')` column and in both category selects. The parent select is `clearable()` with a
    「無（頂層）」 empty choice. The edit page assigns products with a remote picker. A product
    picked here moves out of its old category; a deselected product becomes uncategorised and is
    not deleted. A category with sub-categories cannot be deleted; deleting one leaves its products
    uncategorised. A product that is a bundle component or a live gift cannot be deleted. Each row's ⋯ menu also
    holds the row tools 分類商品 (a lazy dialog of the category's products, absent while it has none), 查看商品 (the
    商品 list filtered by the category), 上層分類 (absent on a top-level category) and 分類資料 (the 分類管理 form in a
    dialog).
  - **滿額贈** (`/admin/promotions`, `PromotionController`): one promotion with the thresholds
    NT$500 (all gifts) and NT$1,000 (choose 1 of 2 limited gifts with historical counters).
    Thresholds → actions → gifts save as one graph, with duplicate amounts (`500` and `500.00`)
    rejected on client and server. Removing a threshold or an action soft-deletes the rows under
    it, so gift counters stay on the trashed rows. 即時試算 is a registered React field
    (`components/PromotionCalculator.tsx`) that previews the gifts of the highest threshold an
    order amount reaches (lower tiers are not added on top) and saves nothing.

  Start with `composer serve` and open http://127.0.0.1:8100/admin/products,
  `/admin/product-categories` or `/admin/promotions`. `composer serve` rebuilds and reseeds the
  database. After editing the calculator or any other workbench `.tsx` file, run
  `composer build-frontend` and reload.
- **排序示範** (sidebar group): `/admin/nav-menus` (網站選單, `treeView(maxDepth: 2)`, 18 seeded menus),
  `/admin/home-banners` (首頁橫幅, `orderable('sort')`, 45 seeded banners over three pages of 20, quick search and
  an 上架狀態 filter; banners 41-45 have no sort value yet) and `/admin/product-category-tree` (分類排序, a
  `treeView` over the product categories whose `orderSaved` refreshes the stored paths, so
  `/admin/product-categories` shows every move).
- Not in the menu, used by the e2e suite: `/admin/_demo/toast` (flashes the same toast every
  time), `/admin/_demo/missing-component` (the guidance shown for an unregistered component) and
  `/admin/_demo/rich-text/{reset,legacy/{id},raw/{id}}` (restore the seeded 商品 rich text, write
  HTML straight into a description as a legacy import would, read what is stored), `POST /admin/_demo/list-tools/reset`
  (puts back the 41 `LT-001`…`LT-041` Grid 示範 items the list-tools e2e pages through, `ListToolsSeeder`, and forgets
  the stock imports) and `/admin/_demo/partner-applications/{reset,claim-tax-id,raw}` (put the seeded 合作申請 back and
  forget the form's drafts, store an application with a given 統一編號 as another user would, read an application and
  the signed-in user's draft count; all three answer 404 outside the e2e suite). The resources `stock-imports` and `showcase-stock` only serve the Grid 示範 dialogs.

The demo menu, routes and dashboard live in `workbench/` and are only active on the dev server,
not under Pest (`tests/Feature/WorkbenchGridsTest.php` registers the two grids itself). Laravel
ships English validation messages only, so the workbench adds `workbench/lang/{zh_TW,zh_CN}/validation.php`
for the common rules: an inline edit that fails validation reads in Chinese. The workbench uses SQLite and the session cookie `brume_workbench_session`, so it
does not clash with other local Laravel apps.

Precompiled mode (`dist/`) is what `brume:install` without `--frontend` uses; it is covered by
`check-dist`, `tests/Feature/AssetsTest.php` (every file the manifest references, lazy chunks and
their CSS included, exists), the install smoke tests below (the precompiled smoke fetches every one
of those files over HTTP and checks the JS and CSS content types) and one browser check:
`WORKBENCH_FRONTEND=precompiled` makes the workbench serve the committed `dist/` (published to
`public/vendor/brume`), which `e2e/serve-precompiled.sh` does for `e2e/tests/precompiled.spec.ts`.

## End-to-end and install smoke tests

    pnpm --dir e2e exec playwright install chromium   # once
    composer e2e      # Playwright + axe against the workbench on port 8100

`composer e2e` starts its own server (`e2e/serve.sh`: builds the workbench frontend, fresh seeded
database, `display_errors=1` so PHP warnings printed into a response fail the suite). It never
reuses a running server: stop `composer serve` first, or run the suite on another port with
`E2E_PORT=8103 composer e2e`. Both use the same SQLite file, so the suite reseeds the database a
running `composer serve` reads. `e2e/tests/grid.spec.ts` ships and deletes seeded orders, so
it runs as its own Playwright project after the other specs. `form.spec.ts` then runs in a separate
`forms` project depending on `grid`, with retries disabled, so its mutations cannot race the seeded
counts. It covers real persistence, keyboard/dirty guards, uploads/extras/sort, action inputs,
quick create, inline editors, axe and 1440×900 / 390×844 light/dark geometry and screenshots.
`ordering.spec.ts` (the `ordering` project, last) drives the drag-sort pages with real pointer drags and the keyboard,
and puts every row it moves back. `rich-text.spec.ts` (the `rich-text` project, after `ordering`) drives the
product editors against the real backend: the seeded sample and its stylesheet, untouched and
edited round trips, image paste/upload and refusals, hostile legacy HTML, the required FAQ answer,
the read-only view, the save shortcut, axe and screenshots. It restores the seeded rich text before
every test. `list-tools.spec.ts` (the `list-tools` project, after `page`) covers the 列表工具 on Grid 示範, 商品分類
and 訂單摘要 against the real stack; it resets its own `LT-` items before each test that writes. The `precompiled` project (last) runs against a second server on `E2E_PORT + 2`
(`E2E_PRECOMPILED_PORT`; same database, committed `dist/` frontend) and checks in the browser that
the lazy editor chunk and its CSS load and the editor is themed. `step-form.spec.ts` (the `step-form` project, after
`operation-log` and before `precompiled`) drives 合作申請: step checks, the 企業-only step, drafts with an upload,
resume and discard, edit-mode jumps, a final 422 that jumps back to an earlier step and the whole flow by keyboard.
`settings.spec.ts` (the `settings` project, after `step-form` and before `precompiled`) drives 系統管理 → 設定: a new
後台名稱 and 主色 reach the sidebar, the accent variable and the login page, a png logo shows in the sidebar and on the
login page, a role holding only 檢視 gets the read-only form and a refused save, plus axe and light/dark 1440/390
screenshots. It starts every test from nothing stored and the seeded roles (`/admin/_demo/settings/reset`).

CI and `composer e2e` install the published UI packages from `frontend/pnpm-lock.yaml` with a
frozen lockfile before building the workbench. The lockfile includes the local UI patches
described in [Frontend assets](#frontend-assets).

Linux screenshot generation requires explicit trusted push `[update-snapshots]` or the workflow's
`update-snapshots` dispatch input. The full browser suite must pass before its bot commits only Linux
PNGs. Review every generated image, then run normal non-update CI; generation itself is not acceptance.

    composer smoke -- 12 precompiled                # or: 12 vite, 13 precompiled, 13 vite

`bin/smoke-install.sh` creates a new Laravel app in `$TMPDIR`, installs this checkout through a
path repository, runs `brume:install`, serves it on port 8101 and checks login, `/admin` and an
`X-Inertia` request with curl. Set `KEEP=1` to keep the scratch app. If `brume:install --frontend`
stops on package.json conflicts (the Laravel 12 skeleton pins vite 7 and laravel-vite-plugin 2,
which Brume's vite 8 toolchain cannot use), the script re-runs it with `--upgrade-deps` and prints
a WARN; add `--no-upgrade` as a third argument to fail instead.

## Frontend assets

`dist/` holds the precompiled frontend and is committed, because Composer installs this package
from git. It is built from `stubs/frontend/app.tsx` (the same file `brume:install --frontend`
copies into projects) with an empty component registry, against the exact
`@brume-ui/brume-*` version in `Brume\Version::UI` plus the checked-in pnpm patches.

    pnpm --dir frontend install --frozen-lockfile
    pnpm --dir frontend build        # rebuild dist/
    pnpm --dir frontend check-dist   # fails if dist/ differs from a fresh build

**Remote Listbox in custom builds.** The default precompiled frontend includes the remote
Listbox changes. The published alpha.51 packages alone lack this feature.
`brume:install --frontend` adds package versions to the host project and leaves the host's
package-manager configuration alone. For a custom pnpm 10 build, copy the three patch files
from `vendor/brume/laravel/frontend/patches/` into the host's `patches/` directory. Merge
the following entries into its root `package.json`, retaining any existing unrelated entries:

```json
{
  "pnpm": {
    "patchedDependencies": {
      "@brume-ui/brume-react@0.1.0-alpha.51": "patches/brume-react-0.1.0-alpha.51.patch",
      "@brume-ui/brume-renderer@0.1.0-alpha.51": "patches/brume-renderer-0.1.0-alpha.51.patch",
      "@brume-ui/brume-schema@0.1.0-alpha.51": "patches/brume-schema-0.1.0-alpha.51.patch"
    }
  }
}
```

Run `pnpm install` and `pnpm brume:build`. Keep the patches and resulting host lockfile together.
If the project already patches one of these versions, reconcile the changes first. Other
package managers need equivalent patches or a UI release that incorporates these changes.

To bump brume-ui, change `Brume\Version::UI` and the five versions in `frontend/package.json`
together (`VersionTest` checks they match), review or retire the version-specific patches,
refresh the lockfile, rebuild and commit `dist/`.

When developing brume-ui at the same time, link the local packages instead of the published ones
(do not commit the resulting `package.json` / lockfile changes):

    cd frontend
    pnpm link ../../brume-ui/packages/tokens
    pnpm link ../../brume-ui/packages/schema
    pnpm link ../../brume-ui/packages/react
    pnpm link ../../brume-ui/packages/renderer
    pnpm link ../../brume-ui/packages/inertia

## Forms and resources

Extend `Brume\Resource\Resource` and register it in your `routes/brume.php`. Its `query()` is the
shared scope for the grid, edits, updates, uploads and deletion; override it for tenant isolation.
All routes include `web`, `brume.auth` and `brume.authorize` (see [Permissions](#permissions)), and every chained shared modifier (middleware, `can`,
domain, constraints, scoped bindings and trashed binding) also reaches the Grid and upload routes.

```php
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Resource\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;

class OrderResource extends Resource
{
    protected string $model = Order::class;
    protected string $name = '訂單';
    protected bool $deletable = true;

    protected function query(): Builder
    {
        return parent::query()->where('shop_id', auth()->user()->shop_id);
    }

    protected function grid(Grid $grid): void
    {
        $grid->column('number', '訂單編號')->primary()->sortable();
        $grid->column('customer', '客戶');
    }

    protected function form(Form $form): void
    {
        $form->text('number', '訂單編號')->required()->rules('max:40')
            ->messages(['required' => '請填寫訂單編號']);
        $form->text('customer', '客戶')->required();
        $form->currency('amount', '金額')->decimals(2);
        $form->image('receipt', '收據')->disk('public')->directory('receipts');
        $form->saving(function ($record, &$values) {
            if (! $record->exists) {
                $record->shop_id = auth()->user()->shop_id;
            }
        });
        $form->viewUrl(fn ($record) => '/orders/'.$record->getKey());
    }
}

Route::brumeResource('orders', OrderResource::class)
    ->middleware('can:manage-orders');
```

The example model needs columns for the declared fields and a decimal cast for `amount`.
The default name prefix is the route group's name plus the dotted URI, e.g. `brume.orders`;
`->names('orders')` chooses another prefix within the group, and
`->name('edit', 'orders.modify')` overrides one action's route name within that group. Names end in `.index`, `.create`,
`.store`, `.edit`, `.update`, `.upload` and `.record-upload`. The form identity is the same prefix
for every action and record. Upload routes execute `store` (create) or `update` (edit); all Grid
endpoints execute `index`. A controller's `middleware()->only()` / `except()` must use those action
names. `create` and `edit` render the generic `brume/page` Inertia component.

Fields: `text`, `textarea`, `email`, `url`, `mobile`, `password`, `hidden`, `display`, `number`,
`decimal`, `currency`, `date`, `datetime`, `dateRange`, `datetimeRange`, `select`, `multipleSelect`,
`radio`, `checkbox`, `switch`, `tags`, `image`, `multipleImage`, `file`, `multipleFile`, `editor`
(rich text, see below), `color`, `tel` (see [Color, telephone and HTML blocks](#color-telephone-and-html-blocks)),
`ip`, `rate`, `slider`, `range`, `icon`, `time`, `timeRange`, `month`, `year`, `timezone`, `captcha`, `idField` and the `button` node
(see [Small input fields](#small-input-fields)).
Use `section`, `row`, `columns`/`column`, `block`, `divider`, `html`, `embeds` and `tabs` to arrange them.
`layout('stacked'|'horizontal')`, `presentation('auto'|'modal'|'page')` and `size('auto'|'sm'|'md'|'lg')`
control presentation; auto uses page mode with three sections or more than sixteen fields.

`rules()` and `messages()` use Laravel validation. The server returns 422 `{message, errors}`
with dotted field paths relative to `values`; client rules use the same translated messages.
Only declared editable fields are written; `readOnly`, `disabled` and `display` inputs are ignored.
Model hidden attributes stay private unless the field explicitly declares `value()`; password
fields always load blank and a blank submitted password preserves the stored password.

Hooks: `creating($form)`, `editing($record, $form)`, `submitted($values)`,
`saving($record, &$values)`, `saved($record)`, `deleting($record)`, `deleted($record)`.
`submitted` or `saving` can return `Feedback` to cancel saving; `saved` can return success feedback.
For resource deletion, `deleting` returning Feedback cancels and rolls back the **whole batch**,
including earlier rows. `deleted` is a void hook and exceptions roll back the batch. A model's
own `deleting` event returning false instead vetoes only that row, retaining partial-success
feedback. Hard-delete file cleanup captures all declared stored uploads before hooks (including
hidden-backed, disabled and readonly fields) and waits for the actual outer transaction commit;
soft deletion, veto, cancellation and rollback preserve files.

Submit `{values: {...}}` to the schema's `submit.url` with its `submit.method`. Success includes
`id`, `feedback` and safe `urls` for list, edit, create and optional view. `after()` selects the
allowed post-save destinations. A page the user may only view calls `withoutSubmit()` (and marks its fields
`readOnly()`): the schema then has no `submit`, so there is no 儲存, no 儲存後 picker and no Ctrl+Enter. Rendering a
form that has neither `submitTo()` nor `withoutSubmit()` throws a `LogicException`. Request create/edit with `X-Brume-Form: 1` to receive a JSON
`PageEnvelope` instead of Inertia; both representations vary on `X-Brume-Form`, preserving other
Vary values. Missing scoped records return 404, as an ErrorPage for pages or ErrorResponse for
JSON/Form-header requests. Every POST/PUT uses CSRF protection; send the encrypted `X-XSRF-TOKEN`.

Uploads accept `field` and `file` at the schema's `uploadUrl`. Use `accept`, `maxSize`, `max`,
`sortable` and `extra` to configure them. Configure `brume.uploads.disk`, `temp_disk`, TTL,
connection allowlist and cleanup scheduling as described below; run Laravel's scheduler so the
hourly `brume:uploads:clean` can execute. Resource forms set their stable identity automatically.

### Shared private uploads across nodes

For ordinary file and image fields, configure shared, non-public Laravel disks on every node.
Use a dedicated object-store bucket or prefix per profile, with private writes, read streams,
listing, metadata and deletion enabled. A shared private filesystem works too. Keep the
default public disk for public assets. For example, in the existing `uploads` config set
`temp_disk` to `pending` and `private_disks` to `['pending', 'vault']`. Then use
`$form->file('document')->disk('vault')`. Both disks must reject anonymous reads. A disk's
name or per-write visibility cannot override a public bucket policy. Avoid public symlinks.

Run the migration adding `brume_uploads.sha256` on each model connection before enabling
the option. Existing unverified tokens for those disks require a fresh upload. All nodes
need the same application key, session backend, profile settings and model database.
The profile worker still needs access to the incoming PHP upload on **its own node**.
After the upload request returns, only the disks and database need to share attachment
state. Saving a step draft extends the token expiry. Submission checks the size and SHA-256
of the staged bytes against the original server-side file, using a request-local temporary
stream. Reserve temporary space up to the configured limit per concurrent submission.
Rollback removes new archives and retains the temporary token for retry. Commit consumes
the token. Schedule `brume:uploads:clean` for each profile to reap expired and orphaned
temporary files. Bucket expiry must allow for renewed drafts.

Register the `brume.download` Gate with a live ownership and permission check in your
service provider. For example, for an avatar exclusively owned by one administrator:

```php
Gate::define('brume.download', static fn ($user, string $disk, string $path): bool =>
    $disk === 'vault' && $user->avatar === $path
);
```

The protected route requires a signed-in user, a ten-minute encrypted ticket bound to the
user, guard and profile, and an affirmative Gate decision. Refresh the form to renew links.
The archive stores only the path and declared extras. PNG, JPEG, WebP and GIF are served
inline. Other files use attachment disposition. Use a separate public disk for permanent
rich-text and Markdown embeds and the public site logo. Private editor uploads are rejected
and a private default disk suppresses the stored logo URL.

`tests/Feature/PrivateUploadWorkerTest.php` exercises separate PHP processes with different
application roots, shared SQLite and private disk roots. It checks renewal, equal-size
tampering, rollback, retry, cleanup, single consumption, download and revocation. Test
your provider's bucket policy and adapter separately before rollout.

### Color, telephone and HTML blocks

| Declaration | Stores | Notes |
| --- | --- | --- |
| `$form->color('label_color', '標籤顏色')` | `#rrggbb` or `null` | Lowercase long form. `->alpha()` also allows `#rrggbbaa`; `->swatches(['#e53935', ...])` adds a row of presets in the picker popover. `#ABC` is expanded to `#aabbcc` on blur (client) and on save (server); anything else is a 422. Swatches may be 3, 4, 6 or 8 digits; an 8-digit swatch needs `alpha()`. |
| `$form->tel('contact_tel', '聯絡電話')` | the text as typed, or `null` | The browser validates the text as typed, so surrounding spaces fail there. The server also validates the value as received (already trimmed when Laravel's `TrimStrings` middleware is enabled) and stores it trimmed. `->pattern()` replaces the default pattern entirely. |
| `$form->html('<p>...</p>')` | nothing | A read-only note between fields. Takes a string, an `Htmlable`, or a closure `fn (?Model $record)` (the record is `null` on the create page). |

`color()` does not accept `->pattern()` (its format is fixed; use `alpha()` for transparency).

Markdown text: Brume itself stores the leading and trailing whitespace of a non-blank `markdown` value as received.
With Laravel's default `TrimStrings` middleware, however, the edges of the text are trimmed before Brume receives
it (a trailing two-space hard break or the indentation of a first-line code block is lost). To keep them, exclude
the input key from trimming, for example `TrimStrings::except(['values.body'])` in a service provider, or
`$middleware->trimStrings(except: ['values.body'])` in `bootstrap/app.php`; use the key that matches your field
(rows inside a repeater are `values.blocks.*.body`).

The `submitted` and `saving` hooks see the raw input (`#ABC`, an untrimmed tel); the canonical value is
what gets written. Migrating: stored colour values that are not hex (`rgba(...)`, named colours) load as
typed and block saving that record until they are corrected.

`color` and `tel` are plain fields, so they also work inside Action forms, quick create, upload
extras, JSON repeater rows and relation rows. `html` is a layout node like `divider`: it is ignored
by validation and by tabbed sections, and is not allowed in Action forms, quick create or upload extras.

**The tel default is Taiwan-shaped.** It accepts `02-2345-6789`, `02-2345-6789#123`, `(04)2345678`,
`0912-345-678` and `+886 2 2345 6789`, with an optional extension (`#`, `ext`, `分機` or `轉`), and
rejects `abc`. For other countries, `->pattern('^\\+?[0-9 ()-]{6,20}$')` replaces it (a bare pattern without delimiters,
written to work in both PCRE and JavaScript with the `u` flag). Write the `^…$` anchors yourself; the
server compiles the pattern with the `D` modifier, so `$` never accepts a trailing newline, but nothing
is anchored for you. Write `~` unescaped: a `\~` is a syntax error in the browser's unicode regex and the
field would reject everything. Use `[0-9]` rather than `\d` if full-width digits must be refused,
since PHP's `\d` matches them under `u` (the built-in tel and mobile patterns already do). Addresses are not a field: use the `TaiwanAddress` custom field
shown under "Register fields and displays in a custom frontend".

**`html()` content is developer-trusted on the server and whitelisted in the browser.** The server
sends your string as it is; the browser parses it into an inert document and rebuilds only these
elements as React elements (no `dangerouslySetInnerHTML`): `p br strong b em i u s code small span a ul ol li`.
The only attribute kept is `href` on `a`, and only for `http:`, `https:`, `mailto:`, `tel:` or a
path starting with a single `/`; every kept link gets `rel="noopener noreferrer"` (and
`target="_blank"` when the source had it). `script style iframe object embed template noscript svg
math title textarea select` are dropped with their content, and any other element is unwrapped
(its children stay). The whitelist stops script, not link or text injection from unescaped record
data, so escape interpolated data with `e()`. Links with a relative path without a leading `/`, a
`#fragment` or a `?query` lose their `href`, and input beyond 100,000 characters is cut. Inside a JSON
repeater row the closure receives the root record; inside a relation row it receives `null`, so do not
rely on the root model there:

```php
$form->html(fn (?Order $order) => '<p>目前狀態：<strong>'.e($order?->status ?? '尚未建立').'</strong></p>');
```

**Coming from Dcat's `$form->html()`?** Tables, forms and anything built in PHP with classes or
inline styles will not survive the whitelist. Put such markup in a registered component and use
`$form->component(...)` (see [Register a custom component](#4-register-a-custom-component---frontend-only)).

### Small input fields

| Declaration | Stores | Notes |
| --- | --- | --- |
| `$form->ip('server_ip', 'Server IP')` | the trimmed string, or `null` | IPv4 (four parts `0`-`255`, no leading zeros) or IPv6 (`::` compression and an embedded IPv4 tail allowed). No zone id (`%eth0`), brackets, port or CIDR. `->v4()` / `->v6()` restrict the version. |
| `$form->rate('discount_rate', 'Discount')` | an ungrouped decimal string, or `null` | The same format as `decimal` with `decimals(0)` by default, shown with a `%` suffix. There are no implicit bounds: add `->min()` / `->max()`. |
| `$form->slider('volume', 'Volume')` | a number, or `null` | `min` defaults to 0, `max` to 100, `step` to 1 (must be above 0), and `min < max`. A value that is not on the step grid is rejected (`7` with `min 0, step 5`); decimal steps such as `0.1` carry no floating-point error. |
| `$form->range('weight', 'Weight', 'weight_min', 'weight_max')` | one decimal per column, each may be `null` | Two columns like `dateRange`. `->decimals()` defaults to 0. When both bounds are present `start <= end` (numeric comparison); the error is shown on the end bound. |
| `$form->icon('icon', 'Icon')` | a lucide icon name in kebab-case (max 64 characters), or `null` | The same naming as the menu's `icon`, e.g. `package`. `->icons([...])` (at most 200) restricts the picker and the validation. |
| `$form->time('opens_at', 'Opens at')` | `HH:mm:ss`, or `null` | 24-hour clock. `->seconds()` shows and accepts seconds. |
| `$form->timeRange('hours', 'Hours', 'opens_at', 'closes_at')` | one `HH:mm:ss` per column | Two columns like `dateRange`. `start <= end` is **not** enforced: an overnight `22:00`-`06:00` saves. `->seconds()` as for `time`. |
| `$form->month('birth_month', 'Birth month')` | an integer `1`-`12`, or `null` | A select; month names follow the locale. |
| `$form->year('founded_year', 'Founded')` | an integer, or `null` | A number field with `min(1900)` and `max(2100)` unless you override them; digits are never grouped. |
| `$form->timezone('timezone', 'Time zone')` | a PHP identifier such as `Asia/Taipei` | A searchable select over `DateTimeZone::listIdentifiers()`, validated on the server with `timezone:all`. Legacy aliases such as `US/Eastern` or `Asia/Calcutta` are not in that list: they are refused, and a stored one loads blank. |
| `$form->idField()` | nothing (read-only) | Shows the record id on the edit page; on the create page the field is left out of the page entirely. Defaults to the name `id` and the label `ID`: `idField('uuid', 'Code')`. |
| `$form->button('Label', $url)` | nothing | A link styled as a button, see below. |

**`idField()`, not `id()`.** `Form::id()` is already the form identity (resources and uploads use it to
recognise a form), so the read-only id sugar is called `idField()`. It returns a `display` field, so
`->label()` and `->value()` still chain.

`ip`, `rate`, `slider`, `icon`, `time`, `range` and `timeRange` are plain fields: they also work in
Action forms, quick create and upload extras (`range` and `timeRange` follow `dateRange`), and in JSON
repeater rows. `button` is a layout node like `html`: it is not allowed in Action forms, quick create or
upload extras, nor in `row()` or directly in `columns()` (wrap it in `column()`).

**`month()` stores an integer, unlike Dcat.** Dcat keeps a two-digit string (`'07'`); here `7` is stored,
which is what you want for an integer column. To keep a padded string in a string column, read and write it
yourself. The recipe below round-trips (blank stays `null`, `3` is stored as `'03'` and loads as March, a
resave stays `'03'`); it is covered by a test:

```php
$form->month('birth_month')
    ->value(fn ($record) => $record->birth_month === null ? null : (int) $record->birth_month)
    ->saveUsing(fn ($record, $value) => $record->forceFill([
        'birth_month' => $value === null || $value === '' ? null : str_pad((string) $value, 2, '0', STR_PAD_LEFT),
    ]));
```

Without the `value()` reader, a string column holding `'07'` loads as `'07'`, which is not one of the
options, so saving it unchanged is refused with a 422. Migrate such data to integers, or use the recipe.

**Time storage and display.** `time` and `timeRange` always store `HH:mm:ss` (`09:05` is saved as
`09:05:00`); the server accepts `HH:mm` and `HH:mm:ss` on either kind of field. A field without
`->seconds()` shows `HH:mm`, and that includes a stored `09:05:30`, which is displayed as `09:05`. The
stored value is still kept whole: saving a record without touching the field writes `09:05:30` back, but
editing the field stores `HH:mm:00`, so the seconds are lost. Use `->seconds()` to show and edit them.
`24:00` and `9:5` are rejected.

**`slider` with no value.** When the record has no value the thumb rests at `min`, but nothing is stored
until the user moves it. A **required** slider is the exception: the client adopts `min` when the form
loads (the thumb cannot be "moved" onto it), so an untouched save stores `min`.

**Conditions on a `rate` field.** An operand compared with a `rate` field
(`Conditions::eq('discount', '5')`) is canonicalised by the server to the field's scale. With
brume-ui up to `0.1.0-alpha.27` the client does not, so with that version write the operand at the
field's scale (`'5.00'` for `->decimals(2)`).

**`icon` names.** Names are lucide icon names in kebab-case (e.g. `shopping-bag`), the same as the menu.
A stored name that lucide does not know is kept (it loads and saves) and is drawn with the menu's fallback
icon. The format is fixed, so `->pattern()` throws; use `->icons()` to narrow the choice. The picker
renders at most the first 120 matches: type to narrow the search.

**`button()` is a link, nothing more.** The URL is an absolute `http(s)://` URL or a site path starting
with a single `/`; `mailto:`, `tel:`, `//host`, `javascript:` and anything containing whitespace are
refused. A literal URL that fails the rule throws `InvalidArgumentException` when the page renders. You may
also pass `fn (?Model $record) => ...`: it receives `null` on the create page and the record on edit, and
when the closure returns something that fails the rule (or `null` or an empty string) the button is left
out of the page and the problem is `report()`ed, so record data cannot 500 the form. `->newTab()` opens a
new tab and `->secondary()` uses the secondary style. For behaviour on click (an API call, a dialog), use
`$form->component(...)`, not `button()`.

```php
$form->button('View list', fn (?ShowcaseItem $item) => route('brume.grid-showcase.index', $item ? ['q' => $item->sku] : [], false));
```

#### Captcha

`$form->captcha()` shows an image and an answer box on the form page. The image comes from
[`mews/captcha`](https://github.com/mewebstudio/captcha).

1. `composer require mews/captcha`. It requires `ext-gd` (Imagick alone does not satisfy its Composer
   requirement). Package discovery registers its
   provider and the `captcha` validation rule; **no config publishing is needed**. Publish
   (`php artisan vendor:publish --provider="Mews\Captcha\CaptchaServiceProvider"`) only to tune sizes,
   characters or lifetime; `->config('flat')` picks another named config from `config/captcha.php`.
2. The answer travels through the session and the **default cache store** between the image and the
   submit. The admin route group needs the session (the default `web` group has it) and the cache must keep
   data between requests: `file`, `database` or `redis` work; the `array` and `null` drivers forget it after
   every request, so every answer is refused (the image route logs a warning when it sees one of them).
3. Without the package (or without its provider registered), declaring `captcha()` throws a `LogicException`
   with the install hint.

```php
$form->text('message', 'Message')->required();
$form->captcha();            // the label follows the locale ("驗證碼" in zh-TW); pass one to override
```

- **It guards only the form's own create/update submit.** Grid inline editing, drag sort, row and batch
  actions and the upload endpoints are separate surfaces and are **not** gated; restrict them yourself
  (policies, throttling) if you need to.
- It is checked before every other field. A wrong or blank answer returns a 422 on `__captcha__` only: the
  other fields are not validated, nothing is saved and no `submitted` or `saving` hook runs. The
  declaration hooks (`creating()` / `editing()`) still run first, because the form is initialised before
  the check.
- An answer works once, and only for `expire` seconds. mews' `expire` defaults to 60 and is read from the
  named config in use (`default` unless you call `->config()`); to raise it publish the config and set, for
  example, `'default' => ['expire' => 180, ...]`, or set `config(['captcha.default.expire' => 180])`.
  After any failed submit (a wrong answer, or a correct one with another field invalid) the answer is
  spent and must be solved again: the browser reloads the image and clears the answer box.
- Case: `default` is case-insensitive; a named config with `'sensitive' => true` (such as `inverse`) is
  case-sensitive.
- The answer is not a form value: it never reaches `saving` callbacks, the model or relation planning. The
  field name is fixed to `__captcha__`; it is always required, so `required(false)`, `readOnly()`,
  `disabled()`, `showWhen()` and `enableWhen()` throw `LogicException`. Only one per form.
- Not available in Action forms, quick create, upload extras, repeater rows, relation-picker rows or
  `embeds`: declaring it there throws `InvalidArgumentException`.
- `CAPTCHA_DISABLE=true` (or `config('captcha.disable')`) removes the field from the form and skips the
  check.
- Two routes exist. Brume's own image route, `GET {prefix}/_brume/captcha/{config?}`, is behind the admin
  login and session and answers 404 when captcha is disabled. mews/captcha also registers its public
  `GET /captcha/{config?}` and `GET /captcha/api/{config?}` routes (with the `web` middleware, no login);
  Brume does not use them, and they stay reachable unless captcha is disabled.

### Structural fields

`keyValue`, `list`, `array` / `table`, `listbox`, `autocomplete`, `tree`, `fieldset` and `when()`.
The Grid 示範 form in the workbench has a 結構型欄位 section with one of each.

| Declaration | Wire value | Stored as |
| --- | --- | --- |
| `$form->keyValue('specs', 'Specs')` | `[{key, value}]` (pairs of strings) | a JSON **object** `{"k": "v"}`; empty stores `{}`. Pair order survives only in a `text` column with an `array` / `json` cast; a native JSON column (MySQL `json`, Postgres `jsonb`) returns keys in the database's order, as in Dcat |
| `$form->list('points', 'Selling points')` | `string[]` | a JSON list; duplicates and order kept |
| `$form->array('rows', 'Rows', fn ($f) => ...)` | the JSON repeater rows | the JSON repeater column (rows carry `_brume.key`) |
| `$form->table('sizes', 'Sizes', fn ($f) => ...)` | the same | the same, shown as a table |
| `$form->listbox('badges', 'Badges')->options([...])` | `string[]` | like `multipleSelect` |
| `$form->autocomplete('brand', 'Brand')->options([...])` | `string \| null` | like `text` (blank becomes `null`) |
| `$form->tree('cats', 'Categories')->nodes($rows)` | `string[]` of node ids | a JSON list of ids, canonical for the mode |
| `$form->fieldset('Advanced', fn ($f) => ...)` | nothing (layout node) | the fields inside it, as usual |

**keyValue.** `keyLabel()`, `valueLabel()`, `max()` (1 to 200, the default and the hard limit). The attribute
needs an `array`, `json`, `object` or `collection` cast; without one, saving throws a `LogicException` (declaring does not).
Keys are trimmed with the JavaScript definition of whitespace (`String.prototype.trim`, one definition on
both sides), must be non-empty and unique (exact, case-sensitive, after trimming; the error is on the second
row's key). Values are never trimmed and an empty value is kept as `""`. A row is dropped only when its trimmed
key and its raw value are both empty. Keys up to 255 and values up to 65,535 characters (code points). A numeric
key such as `"1"` stays a key: the stored JSON is always an object. Loading accepts an object, a list (keys
become `"0"`, `"1"`, ...), `[]`, `null` and a JSON string. A key that starts with a NUL byte is refused with a cell error.

**list.** `min()`, `max()` (0 to 500; anything else throws when declared), `maxLength()` per item (default 255, in characters),
`sortable()` (default on, always emitted). Whitespace-only items are dropped on save, in the browser and on the
server; `min` counts the kept items and also applies to an empty, non-required list.

**array / table.** `array()` is `repeater()`. `table()` is `repeater()->table()`: on a narrow screen rows become
stacked cards. Its direct children must be plain field nodes: no `section`, `row`, `columns`, `block`,
`embeds`, `fieldset`, `group`, nested repeater, relation, upload, `richText`, `keyValue`, `list`, `tree`,
`listbox` or custom field. Declaring one throws. A `when()` inside a table row is fine (see below); the group
nodes it produces are flattened because every field already carries the condition.

**listbox.** A two-pane `multipleSelect` (`appearance: listbox`) accepts either static `options([...])`
or a remote `OptionSource`. Mixing both declarations throws, even with an empty options array.
Both modes preserve selection order as a list of string IDs, support `max()` and reject `excludeSelectedIn()`.

```php
use Brume\Form\ConditionPath;
use Brume\Options\OptionContext;
use Brume\Options\OptionSource;

$form->listbox('product_ids', 'Products')->max(10)->remote(
    OptionSource::make(fn (OptionContext $context) => Product::query()
        ->where('shop_id', $context->dependencies['shop']))
        ->label('name')->search(['name']),
    ['shop' => ConditionPath::root('shop_id')]
);
```

Declare the `shop_id` field in the same form and enforce tenant access in the source query.
Dependencies filter results within that scope. The generated form options route uses the resource
middleware and supports `q`, `page` and `per_page`. The `value[]` lookup resolves selected labels
even outside the current page. The server rechecks every submitted ID against the scoped query
when saving. Store the list in an array-cast column.

**autocomplete.** A `text` field with suggestions that never restrict the value: free text is saved as typed.
`options([...])` takes at most 500 strings (or a closure, resolved lazily once); `remote(OptionSource)` fetches
suggestions through the options endpoint. Static `autocomplete` is a plain field (usable in Action forms, quick
create and upload extras); a remote one is not. During an IME composition Enter neither picks a suggestion nor submits.

**tree.** `nodes()` takes rows (arrays or models, or a closure resolved lazily once) with `idColumn()`,
`titleColumn()`, `parentColumn()`, `rootParentId()`, optional `disabledColumn()`, and `expand(false)` to start collapsed. `disabledColumn()`, like disabled static select options, locks the node in the browser only: a direct request may still add or remove it.
Rows with an empty id are skipped; rows whose parent is empty, the root id or unknown are roots; a cycle, a
duplicate id, more than 2,000 nodes or a depth above 20 throws. Options are built once on first use, so the setters can
be called in any order and a declaration error surfaces when the schema is first built (or validated), not inside
`nodes()`. Modes:

- default (`leaves`): checks cascade and only leaf ids are stored; a stored parent id expands to its leaves;
- `->withParents()` (`all`): cascade, and every fully checked parent is stored too;
- `->independent()`: no cascade, exactly the checked nodes.

The server canonicalises to the mode on every read and write, in the tree's depth-first order. Unknown ids are
dropped on read and refused (422) on write, before `required` is considered. Ids may be ints in the rows; they are
strings on the wire. A legacy comma-separated string is read and trimmed. Parents that are only partly checked are
announced as "mixed" to a screen reader.

**fieldset.** `$form->fieldset('Title', fn (Form $form) => ...)->collapsed()`. It has a stable id, starts
collapsed without a flash, and opens itself (focusing the field) when a submit finds an error inside it.
Collapsing never drops values or skips validation. Not allowed inside `row()` / `columns()` or a table.

**`when()`.** On a single `select`, `radio` or `switch`:

```php
$form->select('shipping', 'Shipping')->options(['home' => 'Home', 'store' => 'Store', 'pickup' => 'Pickup'])
    ->when('home', fn (Form $form) => $form->select('slot', 'Slot')->options([...])->required())
    ->when('in', ['store', 'pickup'], fn (Form $form) => $form->text('note', 'Note'));
```

Operators: `=` (the two-argument form), `!=`, `in`, `notIn`. Anything else throws and points to
`showWhen(Conditions::...)`. On a static select or radio the operand must be one of the options (a typo is a
declaration error); a switch compares with `true` / `false`. `when()` on `multipleSelect`, `checkbox`, `tags` or
`listbox` throws. The closure runs in the same form scope right after the source; every field it declares (at any
depth, including nested fieldsets, rows and sections, but not the fields of a repeater's rows) gets the branch
condition ANDed into its own `showWhen` and the nodes are wrapped in one `group` node. A branch also inherits the
source's effective `showWhen` (its own condition plus the branches it sits in), so a hidden source hides its branches. Inside a repeater row the condition is relative to
the row. A captcha inside a branch throws, and so do a section or fieldset in a branch inside `table()`.

The server enforces the branches, not just the browser: in a hidden branch a `required` rule is not applied, a
posted value is ignored and the stored value is left untouched (tested in the root form and in two repeater rows that
chose different branches). A forged request whose source value is itself invalid keeps its branches conservatively
active on the server.

**Conditions on the new fields.** `showWhen` / `enableWhen` may target `autocomplete` like `text`. `keyValue`,
`list` and `tree` support only `empty` (evaluated on the normalised value: blank rows or items dropped, tree
canonical); any other operator is a declaration error. A value that is not an array makes the conditions that depend on it conservatively active (and the field itself a 422); an array with a wrongly shaped item is evaluated on the raw value and the field is a 422.

**Validation and wrong shapes.** Wrong-shape values (a string for a list, an object for pairs, a non-string item,
invalid UTF-8) are a generic 422 on the field. Over the limits (501 list items, 201 pairs, an item over
`maxLength`) is a 422 on that field or item (`points.3`, `specs.5.key`). Because Laravel's
`ConvertEmptyStringsToNull` middleware turns `""` into `null` before Brume sees it, a `null` key or value counts as
`""` and a `null` list item as a blank item. A host `TrimStrings` middleware would trim list items and pair values
before Brume sees them (unchanged behaviour for every text field). Laravel's `TrimStrings` strips more than JS `trim()` does (for example U+200B and U+0085), so in a default app such keys and items are already trimmed before Brume sees them.

None of `keyValue`, `list`, `tree` or `listbox` is a plain field (they are refused in Action forms, quick create and
upload extras). All of them work inside JSON repeater rows and relation rows, except as a `table` column.

#### Deviations from Dcat

1. `array()` / `table()` rows carry Brume's `_brume.key` row identity in the stored JSON (as every Brume repeater);
   rows written by Dcat load fine and gain a key on first save.
2. `keyValue`: duplicate or empty keys are always rejected (Dcat silently merges duplicates unless a rule is set);
   empty stores `{}`.
3. `list`: blank items are dropped (Dcat saves `""`); rows can be reordered.
4. `listbox` accepts static options or a remote source. There is no `settings()` pass-through to a jQuery plugin.
5. `autocomplete`: suggestions are plain strings or an `OptionSource`; no `configs()` pass-through, no static groups.
6. `tree`: three explicit modes instead of `treeState()` / `exceptParentNode()`; `readOnly()` works; no jstree
   `type()` / `plugins()` / `options()`.
7. `when()`: only on single select, radio and switch; operators `=`, `!=`, `in`, `notIn`; the same column cannot be
   declared in two branches; the condition is also enforced by the server (Dcat is browser-only).
8. `fieldset`: stable ids, starts collapsed without a flash, opens itself when it contains an error.

Not available yet: numeric comparison operators in conditions, `when()` on multi-value sources, remote or lazy
tree nodes and tree search. (`markdown` and `map` are described under "Markdown and map fields".)

#### Migrating from Dcat: `when()`

- **The same column in two branches.** Dcat lets two branches declare the same column
  (`$form->text('note')` under `when(1, ...)` and again under `when(2, ...)`). Brume refuses the duplicate name and
  the error message names the fix: declare the field once and show it for both values,
  `$form->text('note')->showWhen(Conditions::in(Conditions::root('kind'), ['1', '2']))`.
- **Operators.** Dcat's `when()` also has a three-argument form with an operator. Brume supports only `=`, `!=`, `in`
  and `notIn`; any other operator throws. Use `showWhen(Conditions::...)` for what the condition builder offers.
- **Multi-value sources.** Dcat's two-argument `when()` on `multipleSelect` or `checkbox` defaults to `in`. In Brume it
  throws; it needs a "contains" operator that does not exist yet.
- **Values are strings.** Select and radio operands are compared as strings (`0` matches the option `"0"`); switches take
  `true` / `false`.
- **Server side.** Hidden branches are now ignored by the server, so a field that was always posted in Dcat (hidden by
  CSS only) is no longer saved while hidden.

### Step forms and drafts

A long resource form can be filled in one step at a time, with each step checked by the server before the next one
opens, and the user can keep a private draft and come back to it later. The workbench's **合作申請**
(`/admin/partner-applications`, `PartnerApplicationController`) is the demo: 申請類型, then 公司資料 for 企業 only, then
聯絡人與附件 (a repeater and a file upload), then 帳號設定 (a password and its confirmation).

```php
use Brume\Form\Conditions;

protected function form(Form $form): void
{
    $form->steps();                       // drafts are on; steps(drafts: false) turns them off

    $form->section('申請類型', function (Form $form) {
        $form->radio('type', '申請類型')->options(['person' => '個人', 'company' => '企業'])->default('person')->required();
        $form->text('name', '名稱')->required();
    });
    $form->section('公司資料', function (Form $form) {
        $form->text('company_name', '公司名稱')->required();
        $form->text('tax_id', '統一編號')->required()->pattern('^[0-9]{8}$')->unique();
    }, '只有企業申請需要填寫。', Conditions::eq(Conditions::root('type'), 'company'));
    $form->section('帳號設定', function (Form $form) {
        $form->password('password', '登入密碼')->required($form->record() === null)->rules(['min:8']);
        // Never stored; the rules sit here so the error shows on the field the user fixes.
        $form->password('password_confirmation', '確認密碼')->saveUsing(fn () => null)
            ->rules(['required_with:password', 'same:password']);
    });
}
```

**Declaration.** After `steps()` every top-level node is a `section()`, and each section is one step, in order (its key
is the section's `section-N`). Inside a step you can use everything a section holds: fieldsets, rows, columns, blocks,
repeaters, uploads. These throw a `LogicException` that names the form:

- `steps()` together with `tabs()`;
- a top-level field or other node next to the sections;
- `presentation('modal')`: a step form is always a page, so the list's 新增 and the row's 編輯 open the page;
- `steps()` on a form that is not a resource's create/edit form (`Route::brumeResource`). Page forms, quick create and
  action forms cannot have steps.

**Conditional steps: `section(..., showWhen:)`.** The fourth argument of `section()` is a `Conditions`; it works on any
form, not only step forms. While it does not hold, the section and every field in it are hidden: each root field in
it gets `all(section condition, its own showWhen)`. Hidden fields work the way a hidden `showWhen` field always has:
they are not validated, a posted value is ignored, and **the stored value is kept**. Editing a 企業 application and
switching it to 個人 therefore leaves its 公司名稱 and 統一編號 as they were; creating a 個人 application stores them as
`null`. In a step form a hidden section is not a step: the stepper leaves it out and 下一步 skips it.

A step's condition may read any field. Prefer fields of earlier steps: a condition on a field of the same or a later
step makes the stepper change while the user is still filling it in (allowed, but surprising). Steps are counted
again after every change, so a step that appears later is simply visited when the user reaches it.

**What the user sees.** A stepper on top (done, current, upcoming, errored; `aria-current="step"`; below 640 px it
folds into 「第 2／4 步：公司資料」, which opens the list). Only the current step's fields show, and focus moves to the
step heading on every change. On a new record the footer has 上一步, 存草稿 and 下一步; on the last step 下一步 becomes
the usual submit button with its 儲存後 choice, and the stepper only goes back to steps already visited. On an edit page
the submit button is on every step and the stepper goes to any step, because the record is already complete.
Ctrl/⌘+Enter means 下一步 before the last step of a new record, and submit everywhere else.

**Step check.** 下一步 sends every value of the form (so `same`, `required_with`, `required_if` and the like see the other steps)
with the step key to the step endpoint. The server builds the form exactly as for the final save, runs the full
validation, and keeps only the errors of the root fields declared in that step: `204` when there are none, otherwise
`422` with those errors (same shape as a save). An unknown step, or one whose condition hides it, is a `422` on `step`
(「找不到這個步驟。」). A captcha is checked only by the final submit. The final store/update still validates the whole
form; if it fails on an earlier step (a `unique` rule another user won in the meantime), the page jumps to the first
step with an error, marks every errored step and keeps the values.

**Routes.** `Route::brumeResource()` adds these for every resource. On a form without `steps()` the step routes answer
`422` on `step`, and the draft routes answer `404` unless the form has steps with drafts on. Permissions follow store and
update, as the upload routes do, and each has `throttle:120,1`:

| Key | Method and path | Permission of |
| --- | --- | --- |
| `step` | `POST {uri}/_brume/step` | `store` |
| `record-step` | `POST {uri}/{record}/_brume/step` | `update` |
| `draft-save` | `PUT {uri}/_brume/draft` | `store` |
| `draft-discard` | `DELETE {uri}/_brume/draft` | `store` |
| `record-draft-save` | `PUT {uri}/{record}/_brume/draft` | `update` |
| `record-draft-discard` | `DELETE {uri}/{record}/_brume/draft` | `update` |

Like the upload routes, the step and draft routes always answer JSON, also for 401 (signed out), 403 (no permission)
and 404 (no such record, or a form without drafts); they never redirect to the login page or render an error page.

**Drafts.** 存草稿 saves what is on screen; every 下一步 that passes the step check saves too (jumping with the stepper
never does). Saving shows 「草稿已儲存」, a failure 「草稿儲存失敗，畫面上的資料仍保留」 and leaves the screen alone. After a
save the dirty guard lets the user leave until the next edit. When the create or edit page opens and a draft exists, a
banner says 「你在 12/10 14:30 存了一份草稿」 with 繼續填寫 (load it and go to the step it was saved on) and 捨棄草稿.
On an edit page it also warns when the record was changed after the draft was saved: submitting the draft overwrites
those changes. A successful submit deletes the draft.

- **Private.** One draft per user, form and record (create mode is one more). Every read and write is scoped to the
  signed-in user; nobody else's draft is ever returned or overwritten. Saving and discarding are not in the operation log.
- **What is kept.** Only the fields the user may edit (`FormValidator::editableValues`). **Password fields are never
  stored**, at any depth, nor is a captcha answer; the banner asks the user to type passwords again. Uploaded files stay
  as temporary uploads: the draft keeps their tokens and extends their expiry to the draft's retention, and a token
  whose upload is gone is dropped when the draft is loaded. A draft is not validated.
- **Size.** At most `brume.form_drafts.max_bytes` (1 MB) of JSON; a larger one is refused with 「草稿太大（超過 1 MB），無法儲存。」 (the size shown follows `max_bytes`).
- **Retention.** `brume.form_drafts.retention_days` (30): a draft not saved again for that long is deleted by
  `brume:uploads:clean` (already scheduled hourly by `uploads.schedule_cleanup`; there is no separate schedule key).
- **Table and connections.** Drafts live in `brume_form_drafts` (migration
  `2026_12_10_000001_create_brume_form_drafts_table`, run by `php artisan migrate`) on the form model's connection, the
  same one `brume_uploads` uses. **If `brume.uploads.connections` lists other connections, migrate `brume_form_drafts`
  on each of them too**: the clean command prunes drafts connection by connection, and a step form on a connection
  without the table cannot save a draft. On a connection without the table the clean command skips drafts and prints a
  warning naming the connection (run `migrate` there); its temporary uploads are still cleaned.

```php
// config/brume.php
'form_drafts' => [
    'retention_days' => 30,
    'max_bytes' => 1048576,
],
```

### Markdown and map fields

`markdown` and `map`. The Grid 示範 form in the workbench has a 「Markdown 與地圖」 section with one of each
(items 1 and 2 carry seeded content, item 3 is empty).

| Declaration | Wire value | Stored as |
| --- | --- | --- |
| `$form->markdown('body', 'Body')` | `string \| null` | one text column, the Markdown source |
| `$form->map('store', 'Store', 'store_lat', 'store_lng')` | `{lat?: string, lng?: string}` | two columns named only in PHP, like `range` |

Neither is a plain field: both are refused in Action forms, quick create, upload extras and as a `table`-layout
repeater column. Both work in a stacked JSON repeater row and in a relation row. They are
condition operands too: `markdown` behaves like `textarea`, `map` supports only `empty`.

#### markdown

Options: `height(120..2000)` (px), `maxLength(1..65535)`, `images()` (see below), plus the usual `required()`,
`help()` and so on. `minLength()` and `pattern()` throw a `LogicException`.

- **Stored form.** The raw Markdown text. `\r\n` and lone `\r` become `\n` on write. A value that is empty
  after the browser's `trim()` (the JavaScript definition of whitespace) is stored as `null`; any other value is stored
  as it is, never trimmed or rewritten. Raw HTML in the text is kept as text, neither sanitised nor refused.
  Laravel's `TrimStrings` middleware still trims the request before Brume sees it (see the note under
  "Color, telephone and HTML blocks").
- **Length.** `maxLength` counts code points (`mb_strlen`) of the normalised text, so an emoji counts as one and the
  browser and the server agree. The default and the ceiling are 65,535 (a `text` column); 65,536 is a 422 on the
  field. A non-string value and invalid UTF-8 are 422s too.
- **Rendering.** Images referenced in the text are fetched by the admin's browser when the preview renders.
  The editor has a preview, and the browser renders CommonMark plus GFM (tables, strikethrough,
  task lists, autolinks). Raw HTML in the source is shown as text, never rendered. Links and images keep
  only `http:`, `https:`, `mailto:` and relative URLs; links open with `rel="noopener noreferrer" target="_blank"`.
  The server stores text and never renders it. To show a stored value on your own pages:

  ```php
  {!! Str::markdown($post->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
  ```

  (`html_input => 'escape'` shows HTML as text and `allow_unsafe_links => false` drops `javascript:` and similar URLs.)
  Do not use `Str::markdown($text)` with its defaults on admin-entered text.
- **Images.** Off unless the field declares `images()`. Then the toolbar button, paste and drop upload to the
  resource's upload route (the same page-level `uploadUrl`, request and response as `richText`) and insert
  `![name](url)` at the caret. `disk()`, `directory()` (default `brume/{form id}/markdown`), `accept()` and `maxSize()`
  work as for `richText`; only JPEG, PNG, GIF and WebP are accepted, never SVG. As with `richText`, images are stored
  permanently at upload time and never cleaned up, the disk must serve stable public URLs, and the form needs
  `Form::id()` (resource forms have one).

#### map

Options: `provider('leaflet' | 'google')`, `height(160..800)` (px, default 320), `zoom(1..20)` (default 15),
`center($lat, $lng)` (shown while the field is empty; default Taipei), `withoutSearch()` (hides the address search: the Leaflet
search box, or Google's place search; the map and both inputs remain).

- **Columns.** Use `decimal(10, 7)` (about 1 cm; `decimal(10, 7)` holds latitude and longitude alike). Values with more
  than 7 fractional digits that are already stored (a `float` column, or data written elsewhere) are rounded to 7 on
  read, and a submitted value with more than 7 digits is refused.
- **Value.** Plain decimal strings: an optional sign, digits and at most 7 fractional digits, no exponent and no
  spaces. Both blank is an empty point and both columns become `null`. `lat` is within ±90 and `lng` within ±180
  (inclusive). Each bound is judged on its own, with the errors on `store.lat` and `store.lng`; a blank bound next to
  a non-blank one is an error on the blank one, and a wrong shape (a non-empty string, a non-empty list, extra keys) is an error on `store`; an empty array and, with
  Laravel's default `ConvertEmptyStringsToNull`, an empty string count as empty. `required` with both blank is one
  error on `store`. An empty point is `null` in the form values.
- **Read form.** On read the trailing fractional zeros and a `+` sign are dropped (`25.0339000` is shown as
  `25.0339`). Saving an unchanged point does not touch the model: the stored and submitted numbers are compared
  numerically, so `updated_at` stays as it was (checked on SQLite; the same code path serves MySQL `decimal(10,7)`).
- **Marker and inputs.** The map, the draggable marker, a click and a search result write coordinates in the stored
  format; coordinates you type are sent as typed and normalised by the server on save (no `+`, no trailing zeros).
  The inputs always work: when the map code, the tiles or Google fail to load,
  the field shows a short notice and the inputs still accept, validate and save a point.

`config('brume.map')` (defaults):

| Key | Default | Meaning |
|---|---|---|
| `provider` | `'leaflet'` | `'leaflet'` or `'google'`; `google` without a key is an error when the schema is built |
| `tiles.url` / `attribution` / `max_zoom` | OpenStreetMap, `© OpenStreetMap contributors`, 19 | Leaflet tile layer |
| `google.key` / `google.map_id` | `BRUME_GOOGLE_MAPS_KEY` / `BRUME_GOOGLE_MAPS_MAP_ID` | Google only; the key is sent to the browser |
| `center` / `zoom` | Taipei `25.0339, 121.5645` / `15` | shown while the field is empty |
| `geocoder.url` | `https://nominatim.openstreetmap.org/search` | the default `NominatimGeocoder` |
| `geocoder.user_agent` | `Brume admin panel (APP_URL)`, or `BRUME_GEOCODER_USER_AGENT` | identifies your application to Nominatim |
| `geocoder.country_codes` | `null` | e.g. `['tw']` to prefer those countries |
| `geocoder.timeout` / `cache_ttl` | `5` s / `86400` s | request timeout; cache lifetime per normalised query and locale |

A host config that defines its own `map` key replaces this array as a whole (Laravel merges package config
one level deep), so copy the keys you do not change.

**Address search (Leaflet).** The browser never calls Nominatim: it calls `GET {prefix}/_brume/geocode?q=` on your
server (route `brume.geocode`, behind the admin login and `throttle:30,1`), only when the visitor presses
Enter or the search button, never on each keystroke. The answer is `{ results: [{ label, lat, lng }] }` with at most
five places; a `q` that is not 2 to 200 characters is a 422, a throttled geocoder a 429 and an upstream failure a 502
(each shows a notice and leaves the inputs working). Results are cached, and at most one outbound request per second
is made for the whole application (a cache lock), so use a shared cache store (not `array`) on more than one server.
Nominatim's usage policy requires an identifying `User-Agent`, at most one request per second and no autocomplete,
and allows heavy use only on your own instance; read it at https://operations.osmfoundation.org/policies/nominatim/ and
point `geocoder.url` at your own Nominatim (or another compatible service) for more than light admin use.

To use another service, implement `Brume\Map\Geocoder` and bind it; it is bound with `bindIf`, so your binding wins:

```php
use Brume\Map\GeocodeFailed;
use Brume\Map\GeocodeThrottled;
use Brume\Map\Geocoder;

final class MyGeocoder implements Geocoder
{
    /** @return list<array{label: string, lat: string, lng: string}> at most five, lat within ±90 and lng within ±180 */
    public function search(string $query, string $locale): array
    {
        // throw new GeocodeThrottled; when you must not call out yet (answered with 429),
        // throw new GeocodeFailed;    when the service cannot answer (answered with 502).
        return [['label' => 'Taipei Main Station', 'lat' => '25.0478', 'lng' => '121.517']];
    }
}

// in a service provider's register():
$this->app->bind(Geocoder::class, MyGeocoder::class);
```

**Tiles and the tile policy.** `tile.openstreetmap.org` is meant for light use; OpenStreetMap's tile usage policy
forbids heavy use and requires attribution, which the field shows. For production traffic set `tiles.url` to a tile
provider you have an agreement with (or your own).

**Google.** `provider('google')` (or `brume.map.provider = 'google'`) shows a Google map with Google's own place
search box (no `search` route; `withoutSearch()` hides it). Create a key in Google Cloud with **Maps JavaScript API** enabled, **Places API (New)** for
the search box, and, if you want advanced markers or a styled map, a Map ID (`BRUME_GOOGLE_MAPS_MAP_ID`).
The key is sent to every admin's browser, so restrict it by HTTP referrer to your admin origin and to those APIs
and set a quota. **The Google provider is not covered by the automated tests** (they use a stub, and the workbench
does not demo it, because it needs a key); verify it against your own key before relying on it.

**External requests and CSP.** The admin's browser contacts these hosts (they see the admin's IP address, and the tiles
and Google also learn the area being looked at); nothing is sent to them unless a map is on the page. If your
application sends a `Content-Security-Policy`, allow:

| Provider | What is loaded | Hosts | CSP directives |
|---|---|---|---|
| Leaflet | map tiles | the host of `tiles.url` (`https://tile.openstreetmap.org` by default) | `img-src` |
| Leaflet | address search | none from the browser: your server calls the geocoder | (your server's outbound access to `geocoder.url`) |
| Google | the loader and API | `https://maps.googleapis.com` | `script-src`, `connect-src` |
| Google | tiles, icons, fonts and Places | `https://maps.gstatic.com`, `https://*.googleapis.com`, `https://*.gstatic.com`, `https://*.google.com` | `img-src`, `connect-src`, `style-src`, `font-src` as Google's CSP guide lists |

For Google see https://developers.google.com/maps/documentation/javascript/content-security-policy for the current,
authoritative list. The map and the Markdown renderer are lazy chunks of the same origin as the app
(`dist/assets/leaflet-canvas-*` with its CSS, `dist/assets/markdown-render-*`, and `google-canvas-*` for Google), with their
licences in `dist/licenses/map-chunk.txt` and `dist/licenses/markdown-chunk.txt` (every bundled package of the chunk); in `--frontend` mode your bundler splits them the same way.

### Rich text

`editor()` is a WYSIWYG HTML field (Jodit, MIT) for long content such as product descriptions,
including legacy HTML migrated from another system. It stores one HTML string, or `null` for an
empty document (`<p><br></p>`, `<p>&nbsp;</p>` or whitespace only).

```php
$form->editor('description', '商品說明')
    ->height(520)                                  // 120–2000 px (the editor defaults to 500)
    ->contentCss('/storefront/content.css')        // the site's own stylesheet(s), applied inside the editor
    ->disk('public')->directory('products/editor') // where pasted images go (defaults below)
    ->accept(['image/jpeg', 'image/png'])          // jpeg, png, gif, webp only; never SVG
    ->maxSize(2048)                                 // KB, default brume.uploads.max_size
    ->required();

$form->editor('summary')->withoutImages();          // paste/drop of image files is refused
$form->editor('content.body');                      // a JSON path, like any other field
$form->repeater('faqs', '常見問題', fn (Form $row) => $row->editor('answer', '回答')->required()->withoutImages());
$form->editor('erp_note')->readOnly();              // shown in a sandboxed, script-less view
```

- `contentCss()` takes one URL or a list (http, https or relative only); the editing area and the
  read-only view load them, so classes in legacy content look as they do on the site.
- `required()` and every other `required*` rule treat an empty document as missing, on the
  client and the server. `minLength`/`maxLength` measure the raw HTML.
- Not available in Action forms, quick create or upload `extra()` forms (they throw).
- `attributes()` throws: one field stores one HTML string.

**Sanitising.** Every value is cleaned by `Brume\Html\HtmlSanitizer` (HTMLPurifier, LGPL-2.1,
a Composer dependency of this package) both when it is saved and before it is sent to the browser.
A legacy row that contains `<script>`, event handlers or `javascript:` links is cleaned before
it reaches the editor, so nothing in it runs in the admin's session; opening and saving such a
record stores the cleaned version. `saving` hooks see the submitted value (an empty document as
`null`); what is written is always the cleaned one. A read-only editor never writes, so its
stored value stays as it was.

Printing the stored HTML on a storefront (`{!! $product->description !!}`) is safe only because
every write went through this sanitiser.

**What the sanitiser does not protect.** The host owns these:

- **Your own writers.** A `saveUsing()` writer receives the cleaned value (or `null` for an empty
  document); a writer that reads the request itself (`request('description')`) bypasses cleaning.
  The over-limit guard below (an empty save does not overwrite a stored over-limit value) does not
  apply under `saveUsing()`: the closure simply gets `null` for an empty submission.
- **Raw database writes.** Imports, seeders, queue jobs or SQL that write the column directly store
  whatever they are given. Brume cleans it again on its next read, but your storefront does not.
- **Grid inline editors.** A Grid inline `text`/`textarea` editor on a column that a form edits with
  `editor()` stores its text unsanitised. Do not combine them, and escape such columns on output.
- **`allow_fixed => true`** lets content pin blocks over the whole viewport (full-screen overlays).
- **The `configure` hook** can widen the whitelist; whatever it allows is the host's risk. It must
  not rely on owning `AutoFormat.Custom` or `Core.LexerImpl`: Brume appends its own injectors and
  sets its lexer after the hook runs. A hook that finalises the config or builds the HTML
  definition (`finalize()`, `getHTMLDefinition()`) makes every clean throw a `LogicException`,
  because the limits could no longer be installed; reading directives with `get()` is fine.
- **Raised limits.** The time and memory figures below hold for the defaults. `null` for
  `max_attribute_bytes` or `max_classes` leaves only the byte budget; `null` for `max_bytes`
  removes that budget too.
- **Classes.** With `allowed_classes => null` (the default) content may use any class of your
  storefront stylesheet, including ones that hide or reposition things. Give a list to restrict.
- **Layout inside the content.** Absolutely positioned overlays (within the content, `z-index` up
  to 9999) and `display:none` are allowed, so content can cover or hide its own parts.
- **External resources.** An `img` or `background-image` URL on another host makes every visitor's
  browser fetch it (tracking pixels, hotlinking). Upload images instead if that matters.
- **Embeds** are limited to YouTube; nothing else is checked about the video itself.
- **Column type.** The default `max_bytes` is 300,000, more than a MySQL `TEXT` column holds
  (65,535 bytes). Store editor content in `longText` (or `mediumText`), or lower `max_bytes`.
- **Image URLs** are the disk's public URL and are written into the stored HTML as they are. With
  the default `public` disk that URL starts with `APP_URL`, so a wrong `APP_URL`, or moving data
  between hosts, leaves stored images pointing at the old address.

What is kept (from the constants in `src/Html/HtmlSanitizer.php`):

- Elements: `h1`, `h2`, `h3`, `h4`, `h5`, `h6`, `p`, `ul`, `ol`, `li`, `table`, `caption`,
  `thead`, `tbody`, `tfoot`, `tr`, `th`, `td`, `colgroup`, `col`, `img`, `a`, `br`, `strong`, `b`,
  `em`, `i`, `u`, `s`, `sup`, `sub`, `span`, `div`, `article`, `blockquote`, `pre`, `code`, `hr`,
  `iframe`, `input`, `label`. Links may wrap block content.
- Attributes:
  - everywhere: `class`, `style`, `id`;
  - `a[href|target|rel|title]`, `img[src|alt|title|width|height|loading]`;
  - `th`/`td[colspan|rowspan]`, `td[data-th]`, `table[width|border|cellpadding|cellspacing]`,
    `col[span|width]`, `ol[start|type]`;
  - `iframe[src|width|height|allowfullscreen|frameborder|title|loading]`;
  - `input[type|name|checked]` with `type` required and only `checkbox` or `radio`, and
    `label[for]` (CSS-only accordions; nothing can submit or take text input).
- Reserved names: `id`, `input[name]` and `label[for]` values that could clobber the DOM or a form
  (`document`, `location`, `submit`, `_token`, `csrf*`, `__*`, …; `HtmlSanitizer::RESERVED_NAMES`)
  are dropped, attribute only; `brume.html.reserved_names` adds to the list.
- Inline CSS for layout: sizes, margins, padding, borders and radius, colours, fonts and text,
  backgrounds (including `url()`), lists, float, flex (`display`, `justify-content`, `gap`, …),
  `position` with `top`/`right`/`bottom`/`left`, `z-index` up to 9999, `overflow`, `opacity`,
  `box-shadow`, `object-fit`.
- URLs (`href`, `src`, CSS `url()`): http, https, protocol-relative and relative; links also
  `mailto:` and `tel:`. Never `javascript:`, `data:` (images must be uploaded) or other schemes.
- Embeds: an iframe is kept only if its `src` matches `iframe_regexp`; the default is YouTube
  (`youtube.com` / `youtube-nocookie.com`) `/embed/<11-character id>` plus an optional query or
  fragment. The toolbar's video button accepts YouTube URLs only.
- Removed: scripts, styles, forms and other inputs, `object`/`embed`, event handlers,
  `position:fixed` (unless `allow_fixed`), duplicate ids, HTML comments and `!important`.

The output renders the same as the input but is not byte-identical:

- `&nbsp;` and other entities become UTF-8 characters (U+00A0), invalid UTF-8 becomes U+FFFD;
- `style` text is compacted, `url('x')` becomes `url("x")`, named colours become hex
  (`red` → `#FF0000`), punctuation is stripped from `tel:` numbers, boolean attributes are minimised;
- inline formatting around blocks is split: `<b>a<div>x</div>y</b>` becomes
  `<b>a</b><div><b>x</b></div><b>y</b>`, and empty formatting shells may appear around blocks;
- a `<tfoot>` written after `<tbody>` moves before it; a stray `<col>` outside a table is dropped;
- a link nested inside a link is unwrapped, keeping its text.

One structure does not survive: a list or table written *inside* `b`, `i`, `u`, `s`, `em`,
`strong` or `code` is flattened to its text (`<b><ul><li>x</li></ul></b>` becomes `<b></b><b>x</b>`), because
HTMLPurifier cannot repeat the formatting inside list items and cells the way it does inside
paragraphs. Put the formatting inside the items or cells. Inside `a`, `span`, table cells and
`caption`, block content of any kind is kept as written.

Cleaning is idempotent: saving a cleaned value again changes nothing.

**Limits.** Five limits bound what one value may cost to clean; the defaults are about ten times
the largest real legacy document we measured (23 KB, shallow) while keeping a 128 MB PHP worker
safe on the worst markup that fits under them:

- `max_bytes` (300,000): the raw input size, checked first, before anything is parsed. It is also
  the budget for the cleaning itself (see below), and the result has to fit in it again.
- `max_depth` (250): element nesting, measured on the tree the parser builds (tags it closes
  itself, like an unclosed `<li>` or `<p>`, do not add up). The default sits below the parser's own
  limit of 254 levels, so a document that is too deep is refused within milliseconds. Above 253,
  or with `null`, the parser has to read a hostile document to the end first, which can take
  seconds.
- `max_elements` (20,000): elements counted on HTMLPurifier's *projected output*, so heavily nested
  formatting around many blocks (which is split and repeated, see above) is rejected earlier than
  its raw tag count suggests. The result is checked again.
- `max_attribute_bytes` (8,192): the longest single attribute value, measured as parsed; the
  longest in our legacy samples is a 212-byte `style`. One tag may also not hold more than
  `max_attribute_bytes ÷ 8` words (1,024: attribute names and the words inside their values).
- `max_classes` (200): classes on one element (the samples have at most 3).

**The byte budget.** Formatting wrapped around blocks is repeated inside and after every block
*with its attributes*: `<b class="…1 KB…">` around 1,000 paragraphs would be 2 MB of output from
13 KB of input. So before cleaning, and again while HTMLPurifier works, Brume adds up the bytes of
everything that will be written (each tag with its attributes, each repeated copy, and the text)
and refuses the value when that passes 4 × `max_bytes`. The sum is deliberately generous, so a
document that simply fits `max_bytes` is never refused by it: a `style`, `href` or `src` counts
three times its length (cleaning may lengthen it), and more copies are assumed than are usually
made. Every attribute is validated in time proportional to its length, including the class list.

`HtmlSanitizer::limitViolation()` names the limit: `'bytes'` (the input, the budget or the result),
`'depth'`, `'elements'`, or `'attributes'` (`max_attribute_bytes`, `max_classes`, or the words in
one tag). A value whose attribute only passes the limit before cleaning (a 6 KB URL of non-ASCII
characters is 18 KB once percent-encoded) is refused too, since its result could not be read back.

What the defaults accept in practice, measured with 34-byte paragraphs:

| Paragraphs written… | Accepted | What stops the next one |
|---|---|---|
| plain, inside `div`, `span` or `a` | 8,823 (300 KB) | `max_bytes` on the input |
| in table cells, one per row | 5,768 (300 KB) | `max_bytes` on the input |
| inside `<strong>` | 4,411 (150 KB in, 300 KB out) | `max_bytes` on the result: every paragraph gets its own `<strong>` |
| inside `<strong class="lead">` | 3,191 (109 KB in, 300 KB out) | the same, with the class repeated |
| inside `<strong><em>` | 2,222 (76 KB in, 191 KB out) | `max_elements`: 20,000 projected, 11,112 really written |

Cleaning the worst input we could find that the defaults accept (30,000 searched, in a 128 MB
process) takes about 0.7 s and 53 MB on top of the framework; a full 300 KB document of plain
paragraphs or links takes about 0.35 s and 45 MB. Refusing a value takes
milliseconds when a limit is passed in the input itself; a value that is only found too large once
it has been cleaned costs as much as an accepted one.

A save over a limit returns 422 with a field error. Because the cleaned result is checked against
the same limits, a value that saved can always be read back. A *stored* value over a limit (legacy
data, a raw write) loads as an empty editor with a logged warning, so the page still opens; saving
the form without new content does not overwrite it, only new non-empty content replaces it. Raise a
limit only if real content needs it; memory and time grow with it.

`config('brume.html')` (defaults):

| Key | Default | Meaning |
|---|---|---|
| `allow_fixed` | `false` | keep `position:fixed` |
| `allowed_classes` | `null` | `null` keeps any class; a list keeps only those |
| `iframe_regexp` | YouTube `/embed/<11-char id>` | iframe `src` must match; `null` allows no iframe |
| `reserved_names` | `[]` | extra values refused for `id`, `input[name]`, `label[for]` (`'prefix*'` matches a prefix) |
| `max_bytes` | `300_000` | input size limit, and a quarter of the byte budget for cleaning; `null` disables both |
| `max_depth` | `250` | nesting limit; above 253 refusing a deep document gets slow; `null` disables (tens of thousands of levels can crash PHP) |
| `max_elements` | `20_000` | projected element limit; `null` disables |
| `max_attribute_bytes` | `8_192` | longest attribute value, and ÷ 8 the words in one tag; `null` disables |
| `max_classes` | `200` | classes on one element; `null` disables |
| `cache_path` | `null` | `storage/framework/cache/brume-htmlpurifier`, created on demand; `false` disables |
| `configure` | `null` | `callable(HTMLPurifier_Config)`, runs after Brume's settings, before the definition is built |
| `configure_version` | `null` | part of the definition cache key; change it when the hook's behaviour changes |

Changing an option or the hook's source invalidates the cached definition automatically. Use an
invokable class or `[Class::class, 'method']` for `configure` (a closure breaks `config:cache`);
if the hook depends on anything but its own source (env, database), bump `configure_version` or
delete the cache directory. In the hook, call `set()` before `maybeGetRawHTMLDefinition()`, add
tags through `HTML.AllowedElements` plus the raw definition, and remove CSS with
`CSS.ForbiddenProperties`.

**Images.** Pasting or dropping an image file uploads it immediately to the resource's upload
route and inserts `<img src>` with the file's public URL; saving is blocked while an upload is
running. Images are stored **permanently** at upload time (`<uuid>.<ext>` under
`directory()`, default `brume/<form id>/editor`, on `disk()`, default `brume.uploads.disk`):
there is no temporary token, and images later removed from the text, or never saved, are not
cleaned up. The disk must be publicly readable with stable URLs (no signed or temporary URLs: they
would expire inside saved content; a disk without a URL is a 422) and must never execute the files
it serves. Only raster images are accepted: the sniffed type must be JPEG, PNG, GIF or WebP, the
image header must decode, and neither side may exceed `brume.uploads.max_image_dimension` (12000 px;
`null` disables). An editor with images needs a stable `Form::id()` (resource forms have one);
`withoutImages()` does not.

**Frontend.** The editor is a lazy chunk loaded the first time a form shows an editor. The
precompiled `dist/` ships it (`assets/jodit-editor-*.js` and its CSS) with Jodit's licence in
`dist/licenses/jodit.txt`; in `--frontend` (Vite) mode your bundler splits it the same way. The
editing area and the read-only view stay white in dark mode, because legacy content carries its
own dark text colours.

## Temporary form uploads

Forms containing uploads require a stable, explicit `Form::id('resource-name')`. Use the same
identity when rendering the form, accepting temporary uploads, and saving; separate forms must
use separate identities. Temporary tokens also bind the configured Brume auth guard, user, full
field path, and root edit record (or create context).

`Brume\Uploads\UploadController::store(Form $form, Request $request)` accepts `field` and `file`.
Host routes must resolve the scoped record first and apply the resource's middleware, `web`,
`brume.auth`, `brume.authorize` and `throttle:60,1`. Resource upload endpoints are added by the resource registrar.
The built-in owner-only image preview is `brume.uploads.preview`.

Configure disks, the temporary TTL in minutes, and maximum size in KB under `brume.uploads`.
`uploads.safe_extensions` is a positive allowlist of server-detected extensions; general file fields
also enforce it, even with an explicit MIME allowlist. Unknown and active executable formats are
rejected by default. Hosts may extend this list only for reviewed formats, and must configure
public storage so uploaded files can never execute.
`uploads.connections` defaults to the application's default database connection. For models on
other connections, explicitly list every allowed connection and migrate `brume_uploads` on each;
preview and cleanup inspect only that list. No connection name comes from request input.

A single upload without extras stores a path string or null. Multiple uploads store ordered path
arrays; declared extras produce `{path, extra}` entries. A single upload with extras also stores
`{path, extra}`. Multiple uploads, extras, and embedded attributes need an `array` or `json` model
cast, unless `saveUsing()` supplies their writer. Undeclared request metadata and client URLs are ignored; existing protected/server metadata is preserved.

Archival runs inside the model transaction before fill/save. It copies files and consumes token
rows transactionally; outer rollback removes new copies and restores token eligibility. Actual
outer commit deletes temporary files and removed old files. Cleanup uses exact-connection lifecycle events for physical outer commit and rollback, including
Laravel12 committed-child rollbacks; shared-manager native callbacks do not establish ownership. Connection events must be enabled before archival;
an unsupported connection fails before any file mutation. Cleanup failures are reported through
Laravel’s exception handler without changing a completed save outcome; operators must investigate
and remove leftover files. Storage outages are not automatically recovered by this cleanup.
`brume:uploads:clean` deletes expired temporary rows/files and old untracked `brume-tmp/` files;
`uploads.schedule_cleanup` registers it hourly by default.

### Quick create and action inputs

`Grid::quickCreate(fn (Form $form) => $form->text('name')->required())` adds
`POST {list}/_brume/quick-create` and the list's `quickCreate` metadata. Resource
controllers can declare the same fields in `protected quickCreate(Form $form): void`.
Standalone grids must configure `Grid::editUrl()` or set `Form::urls()` inside the
quick-create closure with the real saved record's edit URL before persistence.
Quick create uses the regular form validation, hooks and cancellation response.

`Action::form(fn (Form $form) => $form->textarea('reason')->required())` collects
input before execution. Its handler receives `(Collection $models, Request $request,
array $input)`; the third argument contains only validated editable declarations,
or `[]` when no form was declared. Validation happens before the action transaction.
The dialog starts from the fields' defaults (every `default()` value, plus a required slider's
minimum) and posts them when the user leaves a field alone: `$form->switch('notify')->default(true)`
opens switched on and sends `notify: true`. The server adds no defaults of its own, so a client
that posts no input still gets `[]`.
Quick-create and action fields must be flat and cannot contain uploads, editors or layout
containers. All writes retain the list route's middleware and CSRF protection.

Inline editing also supports `Editor::date(withTime: true)`,
`Editor::currency(symbol: 'NT$', decimals: 2)` and `Editor::tags(['a' => 'Suggestion'])`.
Currency defaults to zero decimals; choose two explicitly for values such as
`"1280.50"`. Decimal normalization uses strings. Tags options are suggestions and
custom strings are accepted; the model attribute must have an array/JSON cast.

### Conditional, composite and recursive declarations

Conditions are immutable JSON ASTs. Equality preserves JSON types; money compares exact canonical
strings. Switches used as condition controllers require boolean wire values (`true`/`false`);
ordinary legacy switches continue accepting Laravel’s 0/1 forms. Readonly controllers use their
authoritative stored value, and an invalid editable controller keeps dependent validation active.
`Conditions::root()` and `Conditions::row()` return scope/path declarations. A row path
starts at the enclosing repeater or selected item, not at a numeric segment guessed from its name.

```php
use Brume\Form\Conditions;
use Brume\Form\Form;
use Brume\Options\OptionSource;

$form->text('reason')->required()
    ->showWhen(Conditions::eq(Conditions::root('status'), 'rejected'));
$form->text('reference')->enableWhen(Conditions::not(Conditions::empty(Conditions::root('name'))));
$form->tags('primary')->excludeSelectedIn([Conditions::root('secondary')]);

$form->repeater('addresses', 'Addresses', function (Form $row) {
    $row->text('label')->required();
    $row->text('instructions')->showWhen(Conditions::eq(Conditions::row('label'), 'Office'));
})->min(1)->max(5)->distinct('label');

$form->component('address', '地址', 'TaiwanAddress')->attributes([
    'zipcode' => 'zipcode', 'county' => 'county', 'district' => 'district', 'address' => 'address',
])->required()->childRules([
    'zipcode' => ['required', 'regex:/^[0-9]{3}$/D'],
    'county' => ['required', 'string'], 'district' => ['required', 'string'],
    'address' => ['required', 'string'],
]);
$form->component('total', 'Total', 'Calculator')->displayOnly();
```

`eq`, `ne`, `in`, `empty`, `all`, `any`, and `not` serialize through `toArray()`. Unknown paths,
activity cycles, reserved identity paths and overlapping composite attribute mappings fail during
declaration resolution. Symmetric exclusions are valid. Hidden model attributes remain protected;
conditions that require a protected model attribute are rejected. Readonly/disabled controllers use
stored/default values, and invalid controlling values keep dependents active for validation.
Inactive submitted values do not enter the writable allowlist. Flat Action and quick-create inputs
support conditions, while remote, exclusion, recursive and custom declarations remain Form-only.

Composite objects write only mapped keys; unknown keys fail validation and missing keys leave their
attributes unchanged. Explicit null clears the mapped attributes when the declared rules permit it.
No temporary address column or saving hook is required. `childRules()` uses relative paths, including
explicit `*` segments inside the custom JSON value. Child rules are server-only and produce errors
such as `address.zipcode`; supported root rules remain in the normal `ClientRule[]` protocol.

JSON repeaters require an array/JSON cast. Stored rows carry `_brume: {key}`; old plain arrays receive
deterministic keys scoped to the root record, declaration, ancestor identities and original position.
The first save persists those keys. New rows use client UUIDs and cannot inherit another stored row's
readonly values. JSON mode rejects `_brume.id`; metadata is not a model attribute mapping.
All JSON child readonly/rules callbacks receive the original nullable **root Form record**, even when
JSON is nested inside a related row. A conversion carrier is never passed to these callbacks.

Relation repeaters use `->relation('children')->orderColumn('position')`. `relationPicker()` takes an
`OptionSource`, supports `multiple(bool)`, `relation()`, `associateBy()`, `restoreRemoved()`, optional `orderColumn()` and
`extra(fn (Form $extra) => ...)`. Selected values are `{id, ...declaredFields}`, without an `extra`
wrapper. The selected id is distinct from any intermediary child id. Direct HasMany picker
foreign keys must be nullable; restoration requires a soft-deletable intermediary relation.

Use `$row->text('sku')->unique()` to reserve a value across the whole related table. For a SKU
that may recur under different owners, use `$row->text('sku')->uniqueWithinParent()` on a HasMany
repeater, direct or intermediary HasMany picker, or BelongsToMany pivot extra. The server resolves
the immediate owner at each depth. Siblings under a new owner share a scope before it has an ID.
For JSON rows, `unique('products', 'sku')` checks an explicit lookup table without excluding the
JSON owner's ID.

Both rules check scalar values across submitted rows and against the database before writes.
An edit can keep the matched row's own value. Values held by other rows remain reserved during
this check, including rows being removed. Add a matching unique index (for example, on
`order_id, sku`) to enforce the same constraint under concurrent writes and database collation.

The immediate owner determines which nested fields can persist. In the matrix below,
**rows** means a HasMany repeater, **links** means an `associateBy()` intermediary picker,
**direct** means a HasMany source picker, **single** means a BelongsTo picker, and **pivot**
means a BelongsToMany picker.

| Immediate owner | Rows | Links | Direct | Single | Pivot | JSON repeater | JSON picker |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Root model | Yes | Yes | Yes | Yes | Yes | Yes | Yes |
| Repeater model | Yes | Yes | Yes | Yes | Yes | Yes | Yes |
| Intermediary model | Yes | Yes | Yes | Yes | Yes | Yes | Yes |
| Direct selection | Yes | Yes | Yes | Yes | Yes | Yes | Yes |
| BelongsTo selection | Yes | Yes | Yes | Yes | Yes | Yes | Yes |
| Pivot extras | No | No | No | No | No | Yes | Yes |
| JSON repeater row | No | No | No | No | No | Yes | Yes |
| JSON picker row | No | No | No | No | No | Yes | Yes |

A selected source must be eligible. New model owners acquire their key on save. A missing
owner or target key aborts the transaction. Pivot extras use the pair of selection keys.
To own a separate Eloquent subtree, use an intermediary model with its own primary key.
Declare JSON columns with suitable array casts, including on a custom pivot.

Removing and adding a hard-deleted row creates a fresh identity. A direct deselection clears
the foreign key, a BelongsTo deselection clears the reference, and a pivot deselection detaches
the link. Reselecting writes the association again. JSON rows are stored as part of their
owner's document. `restoreRemoved()` preserves a soft-deleted intermediary's identity.
The SQLite cases in `tests/Feature/Form/RelationOwnerMatrixTest.php` exercise all 41 allowed
and 15 rejected combinations, including a failure after writing and before commit.

Removing a repeater row or an intermediary also removes the rows it owns through its declared
nested repeaters and `associateBy()` pickers; BelongsTo and direct HasMany selections are sources
and stay as they are. How far that goes depends on how the removed row itself goes:
- A row that is hard-deleted takes its whole subtree: nested rows are soft-deleted where the model
  uses `SoftDeletes` (keeping their counters) and deleted otherwise, and pivots detach. Nested
  rows that were already trashed are force-deleted with everything under them, so they never
  point at the deleted row.
- A row that is soft-deleted stays whole so it can come back: only its soft-deletable nested rows
  are trashed with it (recursively); other nested rows and its pivots stay attached to the trashed
  row. A row that is already trashed is left as it is.
- When `restoreRemoved()` brings an intermediary back, the nested rows its removal trashed come
  back too. The transaction locks the declared soft-deletable subtree and records a common
  whole-second `deleted_at` for newly removed rows. If a previously removed descendant has
  that timestamp or a later one, the batch uses the next second after the latest such row.
  This can put a batch ahead of the clock. Existing tombstones keep their timestamps.
  A selection the save leaves unpicked stays removed. Use comparable timestamps with at
  least second precision throughout the subtree. For compatibility, restoration still
  includes descendants deleted at or after their parent. Older batches that already lost
  this distinction, or independent changes made after a parent was trashed, cannot be
  disambiguated from timestamps alone.

A removed row's uploaded files are deleted after commit only if the row is physically gone,
including a soft-deletable row that a database `cascadeOnDelete` foreign key removed with its
parent; a row that is only trashed keeps them.
Related-row evaluation callbacks receive the parent-owned model (the actual pivot for BTM extras);
new associations receive null even if their source model already exists. JSON evaluation retains the
original nullable global root. Mutating `fill`/`saveUsing` callbacks always receive the real execution
storage target; this is distinct from evaluation authority. Explicit Eloquent bindings cannot live
under a JSON-row storage owner; use relation-mode rows or JSON remote choice IDs instead.

Without `relation()`, a picker stores JSON in its attribute, which needs an `array`/`json` cast:
a list of `{id, ...declaredFields}` objects in the submitted order, or one object (or `null`) for
`multiple(false)`. The selected id is the row identity, so there is no `_brume` key; ids are
strings and unique. Every selection must still be eligible in the `OptionSource` when saved.
Undeclared keys of a kept selection survive; a removed selection's uploaded files are cleaned up
after commit. Extras callbacks receive the nullable root record, as in JSON repeaters.
`associateBy()`, `orderColumn()` and `restoreRemoved()` need a relation. A JSON picker can sit
inside a JSON repeater, but its extras cannot declare Eloquent relations.

```php
// compositions.picks: [{"id":"2","limited":true,"limit":5},{"id":"1","limited":false}]
$form->relationPicker('picks', 'Gifts', $source)->extra(function (Form $row) {
    $row->switch('limited', 'Limited')->default(false);
    $row->number('limit', 'Limit')->min(1)->required()
        ->showWhen(Conditions::eq(Conditions::row('limited'), true));
});
```

`FormDef.rowFields` contains resolved readonly/client-rule snapshots for initial rows, keyed by the
ordered stable `RowContext`. These are presentation metadata outside `values`; the server never
uses submitted snapshots as authorization. An explicit empty rules list clears template rules.
New client rows use template defaults; JSON templates retain the global root context. Reordering
preserves resolved capabilities and inherited parent locks still apply.

```php
$source = OptionSource::make(Product::class)->label('name')->search(['name'])
    ->columns(['name' => 'Product'])->depth('depth');
$form->select('product_id')->remote($source, ['category' => Conditions::root('category_id')]);
$form->relationPicker('freebies', 'Freebies', $source)->relation('freebies')
    ->associateBy('product_id')->restoreRemoved()
    ->extra(fn (Form $row) => $row->number('quantity')->required());
```

`OptionSource` also accepts a Closure receiving `OptionContext` (readonly `record`, `dependencies`,
`rowContext`) and returning a scoped Builder; `sections(labels, scope)` declares section metadata.
Options follow the scoped Builder's own `orderBy` first (for example a stored tree path, so
`depth()` indentation lists each child under its parent); the label and then the key order the
rest and break ties. A single `select()` can be `clearable()`: it shows a clear button that
returns the value to null, and `placeholder()` names that empty choice.
Resource routes generate the options and temporary-upload endpoints and inherit the resource's
route modifiers, authentication and scoped record lookup. No application AJAX endpoint or relation
saving hook is needed. A remote declaration without a bound endpoint throws. Form saves validate
and lock the complete graph on the root connection before executing any write or upload copy.
See [Transactional form relations](docs/relations.md) for eligibility, callback/storage contexts,
source-owned file boundaries, token binding, physical transaction cleanup and the additive nested
upload migration (including its intentionally nonshrinking rollback).

The workbench `/admin/compositions` resource demonstrates model-owned tiers → thresholds → gifts,
pivot extras, BelongsTo extras, direct HasMany selection, a JSON picker (`picks`), JSON-in-JSON notes, conditional required
values, dependent sources, mapped addresses, custom inline editing and nested Uploads. It uses
separate deterministic tables/seeds so existing Order/GridShowcase examples retain their data.
Playground `/#/form-composition` supplements the focused relation/repeater routes. Precompiled
distribution checks use the pinned alpha.51 packages with the checked-in patches. Browser
acceptance must run against the same graph before delivery.

### 資料庫贈品示範與安全升級

在 `/admin/compositions` 開啟任何既有組合，各門檻的「贈品類型」可獨立選擇商品、優惠券或點數。
商品保留原本 `gifts` 關聯、選擇順序、數量、附件與 counter；優惠券必填代碼、精確兩位小數的正金額及
到期時間，點數須為正整數，備註可留空。到期時間使用既有公開 datetime 契約 `YYYY-MM-DDTHH:mm`。
優惠券金額限制在 decimal(12,2) 範圍，點數限制在可跨 SQLite／MySQL 保存的 signed integer 範圍。
這些僅是設定，沒有發券、兌換、點數帳本或排程。每列可選不同分支，排序後儲存，再重新開啟核對原門檻與設定。

切換分支會保留成功儲存前的草稿；儲存只驗證及更新 active 分支。inactive 的既存 scalar／relation 不變；
重新開啟採用伺服器完整資料，隱藏未存草稿不會被永久保留。`gift_type` 僅允許 `product|coupon|points`。
舊資料在升級時預設為 product。新門檻 schema 宣告 defaultValue=product，model 也有 product 預設，
但目前 published alpha15 的新增列不會初始化 editable draft；新增門檻後請明確點選合法類型，再填欄位與儲存。
缺少類型或無效類型的新增請求會回 422。隔離 fresh seed 額外提供 IDs 9、10 的兩門檻範例；既有資料可直接切換，**不用重新 seed**。

升級既有 workbench 時，由部署管理者先確認正在使用的 checkout、DB connection／實體路徑、
`migrations` ledger 與附件目錄，暫停寫入並完成可還原的資料庫與附件備份。
SQLite 使用 SQLite 的 `.backup` 或等效一致性備份，勿在寫入中直接複製單一 DB 主檔而漏掉 WAL。
先在備份副本測試，再於相同 checkout、相同服務設定執行以下唯一指定的新 migration：

```sh
# 在目標 brume-laravel checkout 根目錄；沿用服務的 DB 設定。
gift_migration="$(realpath workbench/database/migrations/2026_11_01_000001_add_gift_demo_types_to_composition_nodes.php)"
test -f "$gift_migration" || exit 1
php vendor/bin/testbench migrate:status --realpath --path="$gift_migration"
php vendor/bin/testbench migrate --realpath --path="$gift_migration" --pretend --no-interaction
php vendor/bin/testbench migrate --realpath --path="$gift_migration" --force --no-interaction
php vendor/bin/testbench migrate:status --realpath --path="$gift_migration"
```

Testbench 會以內部 Laravel app 為相對路徑基準；必須使用上面解析完成的絕對路徑並加 `--realpath`，
否則相對 `--path=workbench/...` 會尋找錯誤目錄而失敗。已驗證此版本的 `migrate:status` 也支援 `--realpath`。

這次只新增 `gift_type`（default product）、nullable `coupon_code`、`coupon_amount`（decimal 12,2）、
`coupon_expires_at`（datetime）、`points`（integer）、`points_note`（text），不更新原有關聯或上傳檔案。
前提為既有 composition tables 已完成舊 migration；status 須先確認新 migration 為 Pending，預覽只含新增欄位。
完成後確認 status 已 Ran，重新開啟同一組合檢查商品、數量、附件及每列 ID，切換優惠券／點數並儲存、重開核對。
**不要執行 workbench:build、migrate:fresh、migrate:refresh、db:seed 或 composer build／serve**：現有 workbench build 會重建並 seed 資料。

`down()` 只移除六個新增欄位，會永久失去券與點數設定；原 nodes／gifts／counters／附件仍保留。
正式環境程式回退可保留新增欄位；如必須還原資料，使用已驗證的備份。
以下 rollback／重套命令只在隔離 fixture 中驗證，不得對使用中的資料庫執行：

```sh
# 僅限隔離 fixture，沿用上面解析完成的 gift_migration。
php vendor/bin/testbench migrate:rollback --realpath --path="$gift_migration" --step=1 --force --no-interaction
php vendor/bin/testbench migrate --realpath --path="$gift_migration" --force --no-interaction
```

`tests/Feature/Form/CompositionUpgradeTest.php` 用獨立 SQLite 實體檔建構舊 schema，保存既有 gift IDs、
counter、position、軟刪除記錄、JSON 備註及附件 SHA-256，再經窄範圍 migrate／down／重套核對。
MySQL CI 使用既有隔離 test DB 的獨立 prefix 執行同一證明；執行結果需以該 CI 為準。
不要將測試命令指向任何試用或正式服務的 DB。

Custom inline cells use `Editor::component('TaiwanAddress', props: [], rules: [...])` and optional
`->attributes([...])` with the same safe mapping. The server rule map uses `''` for the entire value
and relative keys for children; Column `editable(..., rules: ...)` still merges root rules.
PATCH stays `{column, value}`. Custom nested 422 keys remain `column.child`; ordinary editors retain
their previous error shape. Custom JSON retains blank strings where host middleware permits them.
Inline registry eligibility does not grant server authorization.

Owned JSON submission paths preserve object/list container kinds for custom values, including `{}`
and nested empty objects. Laravel validation receives an associative view for its array/child rules;
conditions, saving hooks and custom persistence retain semantic objects (`stdClass`) and lists.
Middleware trimming and blank-to-null transformations still apply. Saving hooks receive these values
before mutation; their replacements are never overwritten by a later raw-request restoration.
JSON `values`/Action `input` envelopes must be objects, not lists. Programmatic PHP array submissions
retain their PHP representation. Custom stored readback restores shapes only for ordinary declared
`array`/`json`/`object` casts, using current raw attributes; application accessors/readers own their
returned semantics. This does not decode arbitrary text columns or change Laravel globally.


### Register fields and displays in a custom frontend

```tsx
createBrumeApp({
  mode: 'vite',
  components, // Existing dashboard/ComponentSlot registrations remain independent.
  fields: { TaiwanAddress: { component: AddressField, inlineEditable: true } },
  displays: { TaiwanAddress: AddressDisplay },
  pages: import.meta.glob('./pages/**/*.tsx'),
});
```

`fields` and `displays` use the renderer's existing `createRegistry` types. Inline eligibility is
explicit per field; form-only registrations stay form-only. `FieldProps.errors` uses relative child
paths and `onChange` receives one semantic value in root forms, nested rows and picker drafts.
Precompiled mode retains unknown-component guidance; application React code requires the custom
frontend installation. See [Frontend assets](#frontend-assets) for the host patch requirements.

### Published frontend verification (maintainers)

All five `@brume-ui/brume-*` dependencies pin `0.1.0-alpha.51` with registry integrity in the
frozen frontend lockfile. The same lockfile pins the React, renderer and schema patch hashes.
`check-package-origins.mjs` rejects source links before the distribution
and ordinary workbench E2E gates. All browser cases, including composition and ordering, run in ordinary E2E.
Linux baseline generation remains opt-in; inspect every changed PNG and run ordinary non-update CI
afterward. The composition baselines retain the reviewed prepublication source PNG bytes.


### 組合表單試用說明

各門檻可獨立選商品、優惠券或點數。切換前的草稿保留到儲存；儲存只更新目前分支，重新開啟後顯示完整既存值。可排序兩列再儲存，核對資料仍屬於原門檻。優惠券與點數僅保存設定，沒有發放、兌換或點數入帳。

Migrating an existing admin? See the [Dcat migration checklist](docs/dcat-migration.md).

### Keyboard navigation and range fields

With UI alpha.51, press Command+K or Ctrl+K to search available pages and
toolbar actions. Use the arrow keys and Enter to select a result, or Escape to
dismiss it. Date and datetime range fields have separate calendar buttons for
the start and end. Existing request keys and validation errors stay on the
corresponding bound. A time-only range can still cross midnight.
