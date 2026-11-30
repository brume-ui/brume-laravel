<?php

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

class MdImagePost extends Model
{
    protected $table = 'rich_posts';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['blocks' => 'array'];

    public function sections()
    {
        return $this->hasMany(MdImageSection::class, 'post_id');
    }
}
class MdImageSection extends Model
{
    protected $table = 'rich_sections';

    protected $guarded = [];

    public $timestamps = false;
}

class MdImageResource extends Resource
{
    public static ?Closure $configure = null;

    protected string $model = MdImagePost::class;

    protected string $name = 'Posts';

    protected function grid(Grid $grid): void
    {
        $grid->column('title');
    }

    protected function form(Form $form): void
    {
        (self::$configure ?? fn (Form $f) => $f->markdown('body')->images())($form);
    }
}

beforeEach(function () {
    MdImageResource::$configure = null;
    Storage::fake('local');
    Storage::fake('public');
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('md-images', MdImageResource::class));
    Route::getRoutes()->refreshNameLookups();
});

function mdUpload($test, ?UploadedFile $file, string $field = 'body', array $extra = [], string $url = '/admin/md-images/_brume/upload')
{
    return $test->post($url, ['field' => $field, 'file' => $file] + $extra, ['Accept' => 'application/json']);
}

function mdConfigure(Closure $configure): void
{
    MdImageResource::$configure = $configure;
}

it('stores the image permanently under the markdown directory and answers with its url', function () {
    $response = mdUpload($this, UploadedFile::fake()->image('photo.png'))->assertOk();
    $files = Storage::disk('public')->allFiles();
    expect($files)->toHaveCount(1)->and($files[0])->toMatch('~^brume/md-images/markdown/[0-9a-f-]{36}\.png$~');
    expect($response->json('url'))->toBe(Storage::disk('public')->url($files[0]))->and($response->json('name'))->toBe('photo.png');
    expect(JsonSchema::errors($response->json(), 'RichTextImageResponse'))->toBe([]);
    $this->assertDatabaseCount('brume_uploads', 0);
});

it('refuses an upload for a markdown field that does not declare images', function () {
    mdConfigure(fn (Form $f) => $f->markdown('body'));
    $response = mdUpload($this, UploadedFile::fake()->image('a.png'))->assertUnprocessable();
    expect($response->json('errors.file.0'))->toBe(__('brume::form.rich_text_images_disabled'));
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('refuses svg, disguised files and non raster types with the rich text messages', function () {
    mdUpload($this, UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))->assertUnprocessable()->assertJsonStructure(['errors' => ['file']]);
    mdUpload($this, UploadedFile::fake()->createWithContent('shell.jpg', '<?php system($_GET["c"]);'))->assertUnprocessable();
    mdUpload($this, UploadedFile::fake()->createWithContent('trunc.gif', 'GIF89a'))->assertUnprocessable();
    expect(Storage::disk('public')->allFiles())->toBe([]);
    mdConfigure(fn (Form $f) => $f->markdown('body')->images()->accept(['image/png']));
    $response = mdUpload($this, UploadedFile::fake()->image('a.gif', 8, 8))->assertUnprocessable();
    expect($response->json('errors.file.0'))->toBe(__('brume::form.upload_type', ['types' => 'PNG']));
});

it('honours maxSize, disk, directory and accept', function () {
    Storage::fake('media');
    mdConfigure(fn (Form $f) => $f->markdown('body')->images()->maxSize(2)->disk('media')->directory('docs/inline/')->accept(['image/png']));
    mdUpload($this, UploadedFile::fake()->image('big.png', 8, 8)->size(3))->assertUnprocessable()->assertJsonStructure(['errors' => ['file']]);
    $response = mdUpload($this, UploadedFile::fake()->image('a.png', 8, 8)->size(1))->assertOk();
    $files = Storage::disk('media')->allFiles();
    expect($files)->toHaveCount(1)->and($files[0])->toMatch('~^docs/inline/[0-9a-f-]{36}\.png$~')->and(Storage::disk('public')->allFiles())->toBe([]);
    expect($response->json('url'))->toBe(Storage::disk('media')->url($files[0]));
});

it('requires authentication like rich text', function () {
    auth('brume')->logout();
    expect(mdUpload($this, UploadedFile::fake()->image('a.png'))->status())->not->toBe(200);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('works for markdown inside a json repeater row', function () {
    mdConfigure(fn (Form $f) => $f->repeater('blocks', 'Blocks', fn (Form $row) => $row->markdown('body')->images()));
    $post = MdImagePost::create(['blocks' => [['body' => 'x']]]);
    $stored = $this->get('/admin/md-images/'.$post->id.'/edit', ['X-Brume-Form' => '1'])->assertOk()->json('page.values.blocks.0._brume.key');
    $url = '/admin/md-images/'.$post->id.'/_brume/upload';
    mdUpload($this, UploadedFile::fake()->image('n.png'), 'blocks.0.body', ['rowContext' => json_encode([['path' => 'blocks', 'key' => $stored]])], $url)->assertOk();
    mdUpload($this, UploadedFile::fake()->image('n.png'), 'blocks.0.body', ['rowContext' => '[]'], $url)->assertUnprocessable();
    expect(Storage::disk('public')->allFiles())->toHaveCount(1);
});

it('works for markdown inside a relation row and refuses a foreign row', function () {
    mdConfigure(fn (Form $f) => $f->repeater('sections', 'Sections', fn (Form $row) => $row->markdown('body')->images())->relation('sections'));
    $post = MdImagePost::create();
    $mine = $post->sections()->create(['body' => 'a']);
    $other = MdImagePost::create()->sections()->create(['body' => 'b']);
    $url = '/admin/md-images/'.$post->id.'/_brume/upload';
    $context = fn ($row) => json_encode([['path' => 'sections', 'key' => 'record:'.$row->id, 'id' => (string) $row->id]]);
    mdUpload($this, UploadedFile::fake()->image('n.png'), 'sections.0.body', ['rowContext' => $context($mine)], $url)->assertOk();
    mdUpload($this, UploadedFile::fake()->image('n.png'), 'sections.0.body', ['rowContext' => $context($other)], $url)->assertUnprocessable();
    expect(Storage::disk('public')->allFiles())->toHaveCount(1);
});

it('does not let a plain sibling field upload', function () {
    mdConfigure(function (Form $f) {
        $f->markdown('body')->images();
        $f->text('title');
    });
    mdUpload($this, UploadedFile::fake()->image('a.png'), 'title')->assertUnprocessable();
    expect(Storage::disk('public')->allFiles())->toBe([]);
});
