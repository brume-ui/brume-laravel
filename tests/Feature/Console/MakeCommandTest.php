<?php

use Brume\Console\Make\ResourceGenerator;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Make\Form;
use Brume\Tests\Support\Make\MakeItem;
use Brume\Tests\Support\Make\MakeStatus;
use Brume\Tests\Support\Make\MakeSupplier;
use Brume\Tests\Support\Make\MakeVisibleItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->makeDir = sys_get_temp_dir().'/brume-make-'.bin2hex(random_bytes(4));
    mkdir($this->makeDir.'/app', 0777, true);
    mkdir($this->makeDir.'/routes', 0777, true);
    $this->app->useAppPath($this->makeDir.'/app');
    $this->routesFile = $this->makeDir.'/routes/brume.php';
    file_put_contents($this->routesFile, "<?php\n\n// Your Brume admin routes.\n");
    config(['brume.routes.host' => $this->routesFile]);
});

afterEach(function () {
    (new Filesystem)->deleteDirectory($this->makeDir);
});

function generatedSource(string $relative = 'Http/Controllers/Admin/MakeItemController.php'): string
{
    return file_get_contents(test()->makeDir.'/app/'.$relative);
}

it('writes a resource for an existing model and adds its route', function () {
    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class])
        ->expectsOutputToContain('app/Http/Controllers/Admin/MakeItemController.php')
        ->assertSuccessful();

    $source = generatedSource();
    expect($source)
        ->toContain('namespace App\Http\Controllers\Admin;')
        ->toContain('use Brume\Tests\Support\Make\MakeItem;')
        ->toContain('class MakeItemController extends Resource')
        ->toContain("protected string \$name = 'Make Item';")
        ->and(file_get_contents($this->routesFile))
        ->toContain('use App\Http\Controllers\Admin\MakeItemController;')
        ->toContain('use Illuminate\Support\Facades\Route;')
        ->toContain("Route::brumeResource('make-items', MakeItemController::class);");

    exec('php -l '.escapeshellarg($this->makeDir.'/app/Http/Controllers/Admin/MakeItemController.php'), $output, $status);
    expect($status)->toBe(0);
    exec('php -l '.escapeshellarg($this->routesFile), $output, $status);
    expect($status)->toBe(0);
});

it('guesses a field for every kind of column', function () {
    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class])->assertSuccessful();

    // Comments, lengths and unsigned flags depend on the driver (SQLite drops them); ColumnGuesserTest covers those.
    expect(generatedSource())
        ->toMatch("/form->text\\('code', '(Code|品號)'\\)->required\\(\\)/u")
        ->toMatch("/form->text\\('name', 'Name'\\)->required\\(\\)/")
        ->toContain("\$form->email('contact_email', 'Contact Email')")
        ->toContain("\$form->url('website', 'Website')")
        ->toContain("\$form->password('password', 'Password');")
        ->toContain("\$form->textarea('description', 'Description');")
        ->toContain("\$form->number('stock', 'Stock')")
        ->toContain("\$form->decimal('price', 'Price')->decimals(2)->required();")
        ->toContain("\$form->switch('is_active', 'Is Active');")
        ->toContain("\$form->select('status', 'Status')->options(['draft' => 'Draft', 'on_sale' => 'On Sale']);")
        ->toContain("\$form->date('released_on', 'Released On');")
        ->toContain("\$form->datetime('published_at', 'Published At');")
        ->toContain('// TODO: ')
        ->toContain("\$form->textarea('meta', 'Meta');")
        ->toContain("\$form->select('make_supplier_id', 'Make Supplier')->remote(OptionSource::make(MakeSupplier::class)->label('title'));")
        ->toContain('use Brume\\Options\\OptionSource;')
        ->toContain('use Brume\\Tests\\Support\\Make\\MakeSupplier;')
        ->not->toContain("\$form->number('id'")
        ->not->toContain("\$form->datetime('created_at'")
        ->not->toContain("\$form->datetime('updated_at'");
});

it('lists the key, the first six shown columns and created_at, with a primary column', function () {
    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class])->assertSuccessful();

    preg_match_all('/\$grid->column\(\'([a-z_]+)\'/', generatedSource(), $matches);

    // password is hidden on the model and description is long text, so neither is listed.
    expect($matches[1])->toBe(['id', 'code', 'name', 'contact_email', 'website', 'stock', 'price', 'created_at'])
        ->and(generatedSource())
        ->toContain("\$grid->column('id', 'Id')->sortable();")
        ->toContain("\$grid->column('name', 'Name')->primary();")
        ->toContain("\$grid->column('price', 'Price')->numeric();")
        ->toContain("\$grid->column('created_at', 'Created At')->sortable();");
});

it('renders and saves through the generated resource', function () {
    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class, '--title' => '品項'])->assertSuccessful();
    require_once $this->makeDir.'/app/Http/Controllers/Admin/MakeItemController.php';

    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])
        ->group(fn () => Route::brumeResource('make-items', 'App\Http\Controllers\Admin\MakeItemController')->names('brume.make-items'));

    $supplier = MakeSupplier::query()->create(['title' => '大同']);
    MakeItem::query()->create(['code' => 'A-1', 'name' => '茶壺', 'price' => '12.50', 'status' => 'draft']);

    foreach (['/admin/make-items', '/admin/make-items/create'] as $uri) {
        $envelope = $this->get($uri)->assertOk()->viewData('page')['props']['envelope'];
        expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
    }

    $this->post('/admin/make-items', ['values' => [
        'code' => 'B-2', 'name' => '茶杯', 'price' => '3.20', 'stock' => 5, 'is_active' => true,
        'status' => 'on_sale', 'make_supplier_id' => (string) $supplier->id, 'password' => 'secret-pass',
    ]], ['Accept' => 'application/json'])->assertOk();

    $item = MakeItem::query()->where('code', 'B-2')->sole();
    expect($item->name)->toBe('茶杯')
        ->and($item->make_supplier_id)->toBe($supplier->id)
        ->and($item->status)->toBe(MakeStatus::OnSale)
        ->and($item->password)->not->toBe('secret-pass');

    $item->forceFill(['meta' => ['color' => 'red'], 'password' => 'kept-secret'])->save();
    $hash = $item->fresh()->password;

    $edit = $this->get("/admin/make-items/{$item->id}/edit")->assertOk()->viewData('page')['props']['envelope'];
    expect(JsonSchema::errors($edit, 'PageEnvelope'))->toBe([]);
    $this->put("/admin/make-items/{$item->id}", ['values' => [
        'code' => 'B-2', 'name' => '大茶杯', 'price' => '3.20', 'stock' => 5, 'is_active' => true, 'status' => 'on_sale', 'password' => '',
    ]], ['Accept' => 'application/json'])->assertOk();
    // The JSON column is not in the form and the password was left empty: both keep their stored values.
    expect($item->fresh())->name->toBe('大茶杯')->meta->toBe(['color' => 'red'])->password->toBe($hash);
});

it('refuses to overwrite without --force', function () {
    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class])->assertSuccessful();
    file_put_contents($this->makeDir.'/app/Http/Controllers/Admin/MakeItemController.php', '<?php // edited');

    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class])
        ->expectsOutputToContain('--force')
        ->assertFailed();
    expect(generatedSource())->toBe('<?php // edited');

    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class, '--force' => true])
        ->expectsOutputToContain('MakeItemController')
        ->assertSuccessful();
    expect(generatedSource())->toContain('class MakeItemController')
        ->and(substr_count(file_get_contents($this->routesFile), 'brumeResource'))->toBe(1);
});

it('accepts a sub folder and a Controller suffix', function () {
    $this->artisan('brume:make', ['name' => 'Shop/MakeItemController', '--model' => MakeItem::class, '--no-route' => true])->assertSuccessful();

    expect(generatedSource('Http/Controllers/Admin/Shop/MakeItemController.php'))
        ->toContain('namespace App\Http\Controllers\Admin\Shop;')
        ->and(file_get_contents($this->routesFile))->not->toContain('brumeResource');
});

it('writes the full class name when the routes file already imports another class of that name', function () {
    file_put_contents($this->routesFile, "<?php\n\nuse App\\Http\\Controllers\\Admin\\Old\\MakeItemController;\n");

    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class])->assertSuccessful();

    $routes = file_get_contents($this->routesFile);
    expect($routes)->toContain("Route::brumeResource('make-items', \\App\\Http\\Controllers\\Admin\\MakeItemController::class);")
        ->and(substr_count($routes, 'use App\Http\Controllers\Admin\MakeItemController;'))->toBe(0);
    exec('php -l '.escapeshellarg($this->routesFile), $output, $status);
    expect($status)->toBe(0);
});

it('prints the route when the routes file is missing', function () {
    unlink($this->routesFile);

    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class])
        ->expectsOutputToContain("Route::brumeResource('make-items', MakeItemController::class);")
        ->assertSuccessful();
    expect(file_exists($this->routesFile))->toBeFalse();
});

it('explains a missing model, a missing table and a bad name', function () {
    $this->artisan('brume:make', ['name' => 'Ghost'])->expectsOutputToContain('App\Models\Ghost')->assertFailed();
    $this->artisan('brume:make', ['name' => 'Ghost', '--model' => stdClass::class])->expectsOutputToContain('stdClass')->assertFailed();
    $this->artisan('brume:make', ['name' => 'Ghost', '--model' => MakeStatus::class])->assertFailed();

    $noTable = new class extends Model
    {
        protected $table = 'no_such_table';
    };
    $this->artisan('brume:make', ['name' => 'Ghost', '--model' => $noTable::class])->expectsOutputToContain('no_such_table')->assertFailed();

    $this->artisan('brume:make', ['name' => '1-bad'])->expectsOutputToContain('1-bad')->assertFailed();
    expect(is_dir($this->makeDir.'/app/Http'))->toBeFalse();
});

it('aliases a model whose short name a Brume class already uses', function () {
    $this->artisan('brume:make', ['name' => 'Form', '--model' => Form::class, '--no-route' => true])->assertSuccessful();

    $file = $this->makeDir.'/app/Http/Controllers/Admin/FormController.php';
    expect(file_get_contents($file))
        ->toContain('use Brume\Tests\Support\Make\Form as FormModel;')
        ->toContain('use Brume\Form\Form;')
        ->toContain('protected string $model = FormModel::class;')
        ->not->toContain('use Brume\Options\OptionSource;');
    exec('php -l '.escapeshellarg($file), $output, $status);
    expect($status)->toBe(0);
});

it('leaves the routes file alone when the URI is taken, it ends with ?>, or the class is already routed', function (string $routes) {
    file_put_contents($this->routesFile, $routes);

    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class])
        ->expectsOutputToContain('routes/brume.php')
        ->assertSuccessful();

    expect(file_get_contents($this->routesFile))->toBe($routes);
})->with([
    'uri taken' => ["<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::brumeResource('make-items', App\\Http\\Controllers\\Admin\\OtherController::class);\n"],
    'closing tag' => ["<?php\n\n// routes\n?>\n"],
    'class routed' => ["<?php\n\nuse App\\Http\\Controllers\\Admin\\MakeItemController;\n\nRoute::brumeResource('items', MakeItemController::class);\n"],
]);

it('reuses a grouped facade import', function () {
    file_put_contents($this->routesFile, "<?php\n\nuse Illuminate\\Support\\Facades\\{Auth, Route};\n");

    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class])->assertSuccessful();

    $routes = file_get_contents($this->routesFile);
    expect($routes)->not->toContain('use Illuminate\\Support\\Facades\\Route;')
        ->and($routes)->toContain("Route::brumeResource('make-items', MakeItemController::class);");
    exec('php -l '.escapeshellarg($this->routesFile), $output, $status);
    expect($status)->toBe(0);
});

it('refuses a bare Controller name', function () {
    $this->artisan('brume:make', ['name' => 'Controller'])->assertFailed();
});

it('treats columns outside a $visible whitelist as hidden and imports no unused related model', function () {
    $this->artisan('brume:make', ['name' => 'MakeVisibleItem', '--model' => MakeVisibleItem::class, '--no-route' => true])->assertSuccessful();

    $source = generatedSource('Http/Controllers/Admin/MakeVisibleItemController.php');
    preg_match_all('/\$form->[a-z]+\(\'([a-z_]+)\'/i', $source, $fields);
    expect($fields[1])->toBe(['code', 'name', 'password']) // the password is write-only, so it stays
        ->and($source)->not->toContain('MakeSupplier')->not->toContain('OptionSource');
});

it('sees a controller already imported through a grouped use', function () {
    $routes = "<?php\n\nuse App\\Http\\Controllers\\Admin\\{MakeItemController, OtherController};\n\nRoute::brumeResource('items', MakeItemController::class);\n";
    file_put_contents($this->routesFile, $routes);

    $this->artisan('brume:make', ['name' => 'MakeItem', '--model' => MakeItem::class])->assertSuccessful();

    expect(file_get_contents($this->routesFile))->toBe($routes);
});

class SupplierWithItems extends MakeSupplier
{
    protected $table = 'make_suppliers';

    public function items(): HasMany
    {
        return $this->hasMany(MakeItem::class, 'make_supplier_id');
    }
}

it('generates filters and scoped has-many fields from explicit columns', function () {
    $code = app(ResourceGenerator::class)->generate('App', 'SupplierController',
        SupplierWithItems::class, null, true, ['items:code,stock']);
    expect($code)->toContain("filters()->like('title'")->toContain("repeater('items'")
        ->toContain("->relation('items')")->toContain("->text('code'")->not->toContain('password');
    expect(fn () => app(ResourceGenerator::class)->generate('App', 'SupplierController',
        SupplierWithItems::class, null, true, ['items:make_supplier_id']))->toThrow(InvalidArgumentException::class);
});
