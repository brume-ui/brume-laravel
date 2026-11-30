<?php

use Brume\Form\Conditions;
use Brume\Form\Fields\Markdown;
use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Form\FormValidator;
use Brume\Grid\Actions\Action;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\CellItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

class MdPost extends Model
{
    protected $table = 'rich_posts';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['blocks' => 'array'];

    public function sections()
    {
        return $this->hasMany(MdSection::class, 'post_id');
    }
}
class MdSection extends Model
{
    protected $table = 'rich_sections';

    protected $guarded = [];

    public $timestamps = false;
}

class MdResource extends Resource
{
    protected string $model = MdPost::class;

    protected string $name = 'Posts';

    protected function grid(Grid $grid): void
    {
        $grid->column('title');
    }

    protected function form(Form $form): void
    {
        $form->markdown('body');
    }
}

function mdForm(?MdPost $record = null): Form
{
    return Form::make(MdPost::class)->id('posts')->forRecord($record)->submitTo('put', '/posts')->urls(fn ($r) => ['edit' => '/posts/'.$r->id]);
}

function mdSave(Form $form, ?Model $record, array $values): array
{
    return (new FormSaver)->save($form, $record, Request::create('/', 'PUT', ['values' => $values]));
}

function mdErrors(Form $form, array $values): array
{
    try {
        FormValidator::validate($form, $values);
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

// Schema

it('serializes the default markdown schema and validates against the vendored schema', function () {
    $field = Form::make(MdPost::class)->markdown('body', 'Body');
    expect(Arr::except($field->toSchema(null), ['rules']))->toBe(['type' => 'markdown', 'name' => 'body', 'label' => 'Body']);
    $form = mdForm();
    $form->markdown('body')->height(400)->maxLength(65535)->required();
    $form->markdown('notes')->images()->accept(['image/png'])->maxSize(2);
    $page = ['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))];
    expect(JsonSchema::errors($page, 'PageEnvelope'))->toBe([]);
    $nodes = $page['page']['form']['nodes'];
    expect($nodes[0]['field'])->toMatchArray(['height' => 400, 'maxLength' => 65535])
        ->and($nodes[1]['field']['images'])->toBe(['accept' => ['image/png'], 'maxSize' => 2048]);
});

it('keeps images off unless declared and requires a form id for them', function () {
    expect(Form::make(MdPost::class)->markdown('body')->imagesEnabled())->toBeFalse();
    $form = Form::make(MdPost::class)->submitTo('post', '/posts');
    $form->markdown('body')->images();
    expect(fn () => $form->toSchema(Request::create('/')))->toThrow(LogicException::class);
    $form->id('posts');
    expect($form->toSchema(Request::create('/')))->toHaveKey('form');
    $nested = Form::make(MdPost::class)->submitTo('post', '/posts');
    $nested->repeater('blocks', 'Blocks', fn (Form $row) => $row->markdown('body')->images());
    expect(fn () => $nested->toSchema(Request::create('/')))->toThrow(LogicException::class);
    $plain = Form::make(MdPost::class)->submitTo('post', '/posts');
    $plain->markdown('body');
    expect($plain->toSchema(Request::create('/')))->toHaveKey('form');
});

it('checks the declared bounds and image options', function () {
    $field = new Markdown('body');
    expect(fn () => $field->height(119))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->height(2001))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->maxLength(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->maxLength(65536))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->accept(['image/svg+xml']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->accept([]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->maxSize(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->directory('../x'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->attributes(['a' => 'b']))->toThrow(InvalidArgumentException::class);
    expect($field->directoryFor('posts'))->toBe('brume/posts/markdown')->and($field->directory('a/b')->directoryFor('posts'))->toBe('a/b');
});

// Values

it('stores the text byte for byte apart from line endings', function () {
    $text = "# T\r\n\r\n<script>alert(1)</script>\r<img onerror=x>\n[x](javascript:alert(1))  \n  indented\n";
    $post = MdPost::create();
    $form = mdForm($post);
    $form->markdown('body');
    mdSave($form, $post, ['body' => $text]);
    expect($post->fresh()->body)->toBe("# T\n\n<script>alert(1)</script>\n<img onerror=x>\n[x](javascript:alert(1))  \n  indented\n");
});

it('stores null for text that is empty after a javascript trim', function (string $blank) {
    $post = MdPost::create(['body' => 'old']);
    $form = mdForm($post);
    $form->markdown('body');
    mdSave($form, $post, ['body' => $blank]);
    expect($post->fresh()->body)->toBeNull();
})->with(['', '   ', "\r\n\t", "\u{A0}\u{3000}\u{FEFF}", "\u{2028}"]);

it('does not trim non blank text', function () {
    $post = MdPost::create();
    $form = mdForm($post);
    $form->markdown('body');
    mdSave($form, $post, ['body' => "  a \n"]);
    expect($post->fresh()->body)->toBe("  a \n");
});

it('treats a whitespace only value as empty for required and skips other rules', function () {
    $form = mdForm();
    $form->markdown('body')->required()->maxLength(3);
    expect(array_keys(mdErrors($form, ['body' => " \r\n "])))->toBe(['body'])
        ->and(mdErrors($form, ['body' => null]))->toHaveKey('body')
        ->and(mdErrors($form, ['body' => 'abc']))->toBe([]);
    $optional = mdForm();
    $optional->markdown('body')->maxLength(3);
    expect(mdErrors($optional, ['body' => '      ']))->toBe([]);
});

it('counts code points of the normalised text', function () {
    $form = mdForm();
    $form->markdown('body')->maxLength(3);
    expect(mdErrors($form, ['body' => "a\r\nb"]))->toBe([])                // 3 after normalisation, 4 raw
        ->and(mdErrors($form, ['body' => "\u{1F600}\u{1F600}\u{1F600}"]))->toBe([]) // 3 code points, 12 bytes, 6 UTF-16 units
        ->and(mdErrors($form, ['body' => "\u{1F600}\u{1F600}\u{1F600}x"]))->toHaveKey('body')
        ->and(mdErrors($form, ['body' => "a\r\nbc"]))->toHaveKey('body');
});

it('has a default and ceiling of 65535 code points', function () {
    $form = mdForm();
    $form->markdown('body');
    $at = str_repeat("\u{1F600}", 65535);
    expect(mdErrors($form, ['body' => $at]))->toBe([])
        ->and(mdErrors($form, ['body' => $at.'a']))->toHaveKey('body')
        // 32768 CRLF pairs are 65,536 raw code points but 32,768 after normalisation
        ->and(mdErrors($form, ['body' => str_repeat("\r\n", 32768)]))->toBe([]);
});

it('rejects invalid utf-8 and a non-string value on the field', function () {
    $form = mdForm();
    $form->markdown('body');
    expect(mdErrors($form, ['body' => "ok \xC3\x28"]))->toHaveKey('body')
        ->and(mdErrors($form, ['body' => 5]))->toHaveKey('body')
        ->and(mdErrors($form, ['body' => ['a']]))->toHaveKey('body');
    $post = MdPost::create(['body' => 'keep']);
    expect(fn () => mdSave($form, $post, ['body' => "bad \xFF"]))->toThrow(ValidationException::class);
    expect($post->fresh()->body)->toBe('keep');
});

it('translates the encoding message in every locale', function (string $locale) {
    app()->setLocale($locale);
    expect(__('brume::form.markdown_encoding', ['attribute' => 'x']))->not->toBe('brume::form.markdown_encoding');
})->with(['en', 'zh_TW', 'zh_CN']);

it('reads the stored text unchanged', function () {
    $post = MdPost::create(['body' => "a\r\nb"]);
    $form = mdForm($post);
    $form->markdown('body');
    expect($form->toSchema(Request::create('/'))['values']['body'])->toBe("a\r\nb");
    $empty = mdForm(MdPost::create());
    $empty->markdown('body');
    expect($empty->toSchema(Request::create('/'))['values']['body'])->toBeNull();
});

it('lets saveUsing see the normalised value', function () {
    $post = MdPost::create();
    $form = mdForm($post);
    $seen = null;
    $form->markdown('body')->saveUsing(function ($record, $value) use (&$seen) {
        $seen = $value;
    });
    mdSave($form, $post, ['body' => "a\r\nb"]);
    expect($seen)->toBe("a\nb");
});

// Review focus 3, over HTTP

it('agrees with the client on length and stored text over http', function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('md-posts', MdResource::class));
    Route::getRoutes()->refreshNameLookups();
    $astral = str_repeat("\u{1F600}", 32767)."\r\n".str_repeat("\u{1F600}", 32767);
    $this->postJson('/admin/md-posts', ['values' => ['body' => $astral]])->assertOk();
    expect(MdPost::query()->latest('id')->first()->body)->toBe(str_replace("\r\n", "\n", $astral));
    $exact = str_repeat("\u{1F600}", 65535);
    $this->postJson('/admin/md-posts', ['values' => ['body' => $exact]])->assertOk();
    expect(mb_strlen(MdPost::query()->latest('id')->first()->body))->toBe(65535);
    $count = MdPost::count();
    $this->postJson('/admin/md-posts', ['values' => ['body' => $exact.'x']])->assertUnprocessable()->assertJsonValidationErrors('body');
    expect(MdPost::count())->toBe($count);
});

// Composition

it('works in json repeater rows and relation rows', function () {
    $post = MdPost::create();
    $form = mdForm($post);
    $form->repeater('blocks', 'Blocks', fn (Form $row) => $row->markdown('body'));
    mdSave($form, $post, ['blocks' => [['_brume' => ['key' => 'a'], 'body' => "x\r\ny"], ['_brume' => ['key' => 'b'], 'body' => '  ']]]);
    $blocks = $post->fresh()->blocks;
    expect($blocks[0]['body'])->toBe("x\ny")->and($blocks[1]['body'])->toBeNull();

    $section = $post->sections()->create(['body' => 'old']);
    $rel = mdForm($post);
    $rel->repeater('sections', 'Sections', fn (Form $row) => $row->markdown('body'))->relation('sections');
    mdSave($rel, $post, ['sections' => [['_brume' => ['key' => 'record:'.$section->id, 'id' => (string) $section->id], 'body' => "# a\r\n"], ['_brume' => ['key' => 'new'], 'body' => 'second']]]);
    expect($post->sections()->orderBy('id')->pluck('body')->all())->toBe(["# a\n", 'second']);
    $errors = mdErrors((function () {
        $f = mdForm();
        $f->repeater('blocks', 'Blocks', fn (Form $row) => $row->markdown('body')->maxLength(2));

        return $f;
    })(), ['blocks' => [['_brume' => ['key' => 'a'], 'body' => 'abc']]]);
    expect($errors)->toHaveKey('blocks.0.body');
});

it('is long and rejected where plain fields are required', function () {
    $fields = fn (Form $form) => $form->markdown('body');
    expect(Form::make(MdPost::class)->markdown('body')->isLong())->toBeTrue();
    expect(fn () => Grid::make(CellItem::class)->quickCreate($fields)->quickForm())->toThrow(InvalidArgumentException::class, 'Upload extras must be flat non-upload fields.')
        ->and(fn () => Action::make('bad', 'Bad')->form($fields))->toThrow(InvalidArgumentException::class, 'Upload extras must be flat non-upload fields.')
        ->and(fn () => Form::make(MdPost::class)->image('cover')->extra($fields))->toThrow(InvalidArgumentException::class, 'Upload extras must be flat non-upload fields.');
});

it('refuses markdown as a table repeater column', function () {
    $form = Form::make(MdPost::class);
    expect(fn () => $form->repeater('blocks', 'Blocks', fn (Form $row) => $row->markdown('body'))->table())->toThrow(InvalidArgumentException::class, 'plain fields');
});

it('behaves like a textarea as a condition operand', function () {
    $form = mdForm();
    $form->markdown('body');
    $form->text('extra')->required()->showWhen(Conditions::eq(Conditions::root('body'), "a\nb"));
    expect(mdErrors($form, ['body' => "a\r\nb"]))->toHaveKey('extra')
        ->and(mdErrors($form, ['body' => "a\nb"]))->toHaveKey('extra')
        ->and(mdErrors($form, ['body' => 'other']))->toBe([]);
});

// Review round 1

it('stores leading and trailing whitespace untouched over http when nothing upstream trims (Brume own behaviour)', function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('md-trim', MdResource::class));
    Route::getRoutes()->refreshNameLookups();
    // The testbench app must not trim here; Brume's own storage is what is pinned.
    TrimStrings::except(['values.body']);
    $this->postJson('/admin/md-trim', ['values' => ['body' => "    code\r\n\r\ntext  "]])->assertOk();
    expect(MdPost::query()->latest('id')->first()->body)->toBe("    code\n\ntext  ");
});

it('emits the default and the declared maxLength client rule', function () {
    $default = Form::make(MdPost::class)->markdown('body')->toSchema(null)['rules'];
    expect(collect($default)->firstWhere('rule', 'maxLength')['value'])->toBe(65535);
    $declared = Form::make(MdPost::class)->markdown('body')->maxLength(100)->toSchema(null);
    expect(collect($declared['rules'])->where('rule', 'maxLength')->all())->toHaveCount(1)
        ->and(collect($declared['rules'])->firstWhere('rule', 'maxLength')['value'])->toBe(100)
        ->and($declared['maxLength'])->toBe(100);
});

it('refuses the inherited minLength and pattern options', function () {
    $field = new Markdown('body');
    expect(fn () => $field->minLength(1))->toThrow(LogicException::class, 'minimum length')
        ->and(fn () => $field->pattern('^a$'))->toThrow(LogicException::class, 'pattern');
});

it('keys invalid utf-8 inside a json repeater row to the row path', function () {
    $post = MdPost::create();
    $form = mdForm($post);
    $form->repeater('blocks', 'Blocks', fn (Form $row) => $row->markdown('body'));
    $errors = mdErrors($form, ['blocks' => [['_brume' => ['key' => 'a'], 'body' => "bad \xC3\x28"]]]);
    expect($errors)->toHaveKey('blocks.0.body');
    expect(fn () => mdSave($form, $post, ['blocks' => [['_brume' => ['key' => 'a'], 'body' => "bad \xFF"]]]))->toThrow(ValidationException::class);
    expect($post->fresh()->blocks)->toBeNull();
});
