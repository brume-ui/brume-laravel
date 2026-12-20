<?php

use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Options\OptionSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MatrixItem extends Model
{
    use SoftDeletes;

    protected $table = 'matrix_items';

    protected $guarded = [];

    protected $casts = ['payload' => 'array', 'picks' => 'array'];

    public $timestamps = false;

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function unkeyedChildren()
    {
        return $this->hasMany(self::class, 'parent_code', 'name');
    }

    public function unkeyedTarget()
    {
        return $this->belongsTo(self::class, 'target_code', 'name');
    }

    public function unkeyedParts()
    {
        return $this->belongsToMany(self::class, 'matrix_part_codes', 'container_id', 'part_code', 'id', 'name');
    }

    public function unkeyedContainer()
    {
        return $this->belongsToMany(self::class, 'matrix_container_codes', 'container_code', 'part_id', 'name', 'id');
    }

    public function links()
    {
        return $this->hasMany(self::class, 'holder_id');
    }

    public function direct()
    {
        return $this->hasMany(self::class, 'recipient_id');
    }

    public function target()
    {
        return $this->belongsTo(self::class, 'target_id');
    }

    public function parts()
    {
        return $this->belongsToMany(self::class, 'matrix_parts', 'container_id', 'part_id')
            ->using(MatrixPivot::class)->withPivot(['payload', 'picks']);
    }
}

class MatrixPivot extends Pivot
{
    protected $casts = ['payload' => 'array', 'picks' => 'array'];

    public $timestamps = false;

    // A real method is not proof of a stable owner key.
    public function children()
    {
        return $this->hasMany(MatrixItem::class, 'parent_id');
    }
}

beforeEach(function () {
    Schema::create('matrix_items', function ($table) {
        $table->id();
        foreach (['parent_id', 'holder_id', 'recipient_id', 'target_id', 'option_id'] as $column) {
            $table->integer($column)->nullable();
        }
        $table->string('parent_code')->nullable();
        $table->string('target_code')->nullable();
        $table->string('name')->nullable();
        $table->json('payload')->nullable();
        $table->json('picks')->nullable();
        $table->softDeletes();
    });
    // Match both sides of each alternate key, including PostgreSQL's typed JOINs.
    Schema::create('matrix_part_codes', function ($table) {
        $table->integer('container_id');
        $table->string('part_code');
    });
    Schema::create('matrix_container_codes', function ($table) {
        $table->string('container_code');
        $table->integer('part_id');
    });
    Schema::create('matrix_parts', function ($table) {
        $table->integer('container_id');
        $table->integer('part_id');
        $table->json('payload')->nullable();
        $table->json('picks')->nullable();
        $table->primary(['container_id', 'part_id']);
    });
});

const MATRIX_RELATIONS = ['children', 'links', 'direct', 'target', 'parts'];
const MATRIX_JSON = ['payload', 'picks'];

function matrixDeclare(Form $form, string $kind, Closure $extra): void
{
    if ($kind === 'root') {
        $extra($form);

        return;
    }
    if (in_array($kind, ['payload', 'children'])) {
        $field = $form->repeater($kind, $kind, $extra);
    } else {
        $field = $form->relationPicker($kind, $kind, OptionSource::make(MatrixItem::class)->label('name'))->multiple($kind !== 'target')->extra($extra);
    }
    if (in_array($kind, MATRIX_RELATIONS)) {
        $field->relation($kind);
    }
    if ($kind === 'links') {
        $field->associateBy('option_id')->restoreRemoved();
    }
}

function matrixWrap(string $kind, MatrixItem $selected, array $extra, ?int $existing = null): array
{
    if ($kind === 'root') {
        return $extra;
    }
    $row = match ($kind) {
        'payload','children' => ['_brume' => $existing === null ? ['key' => 'new'] : ['key' => 'record:'.$existing, 'id' => (string) $existing]],
        default => ['id' => (string) $selected->id],
    } + $extra;

    return [$kind => $kind === 'target' ? $row : [$row]];
}

function matrixOwner(MatrixItem $root, string $kind): Model|array
{
    $root = $root->fresh();

    return match ($kind) {
        'root' => $root,
        'parts' => $root->parts()->firstOrFail()->pivot,
        'payload','picks' => $root->{$kind}[0],
        default => $root->{$kind}()->firstOrFail(),
    };
}

function matrixRead(Model|array $owner, string $kind): mixed
{
    return match ($kind) {
        'payload','picks' => data_get($owner, $kind.'.0.name'),
        'links' => $owner->links()->value('option_id'),
        'children' => $owner->children()->value('name'),
        default => $owner->{$kind}()->first()?->id,
    };
}

dataset('owned edges', function () {
    foreach (['root', ...MATRIX_RELATIONS, 'payload', 'picks'] as $owner) {
        foreach ([...MATRIX_RELATIONS, ...MATRIX_JSON] as $kind) {
            if (in_array($owner, ['parts', ...MATRIX_JSON]) && in_array($kind, MATRIX_RELATIONS)) {
                continue;
            }
            yield "$owner → $kind" => [$owner, $kind];
        }
    }
});

it('creates, rolls back a removal, removes and reselects each supported edge', function (string $owner, string $kind) {
    $root = MatrixItem::create();
    $parent = MatrixItem::create(['name' => 'outer']);
    $selected = MatrixItem::create(['name' => 'inner']);
    $form = Form::make(MatrixItem::class)->urls(fn () => ['edit' => '/matrix']);
    matrixDeclare($form, $owner, fn ($row) => matrixDeclare($row, $kind, function ($extra) use ($kind) {
        if (in_array($kind, ['children', ...MATRIX_JSON])) {
            $extra->text('name');
        }
    }));
    $fail = false;
    $form->saved(function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('post-write failure');
        }
    });
    $write = function (bool $attach) use ($form, $owner, $kind, $parent, $selected, $root) {
        $existing = $owner === 'children' ? $root->children()->value('id') : null;
        $child = $attach ? matrixWrap($kind, $selected, in_array($kind, ['children', ...MATRIX_JSON]) ? ['name' => 'value'] : []) : [$kind => $kind === 'target' ? null : []];
        $input = matrixWrap($owner, $parent, $child, $existing);
        (new FormSaver)->save($form, $root->fresh(), Request::create('/', 'PUT', ['values' => $input]));
    };
    $read = fn () => matrixRead(matrixOwner($root, $owner), $kind);
    $expected = in_array($kind, ['children', ...MATRIX_JSON]) ? 'value' : $selected->id;
    $write(true);
    expect($read())->toBe($expected);
    $link = $kind === 'links' ? matrixOwner($root, $owner)->links()->firstOrFail() : null;
    $fail = true;
    expect(fn () => $write(false))->toThrow(RuntimeException::class, 'post-write failure');
    expect($read())->toBe($expected);
    $fail = false;
    $write(false);
    expect($read())->toBeNull()->and($selected->fresh())->not->toBeNull();
    if ($link) {
        expect($link->fresh()->trashed())->toBeTrue();
    }
    $write(true);
    expect($read())->toBe($expected);
    if ($link) {
        expect(matrixOwner($root, $owner)->links()->firstOrFail()->id)->toBe($link->id);
    }
})->with('owned edges');

it('rejects model edges on JSON and pivot owners before writing', function (string $owner, string $kind) {
    $root = MatrixItem::create();
    $selected = MatrixItem::create();
    $form = Form::make(MatrixItem::class)->urls(fn () => ['edit' => '/matrix']);
    matrixDeclare($form, $owner, fn ($row) => matrixDeclare($row, $kind, fn ($child) => $child->text('name')));
    $input = matrixWrap($owner, $selected, matrixWrap($kind, $selected, ['name' => 'forbidden']));
    expect(fn () => (new FormSaver)->save($form, $root, Request::create('/', 'PUT', ['values' => $input])))
        ->toThrow(InvalidArgumentException::class, $owner === 'parts' ? 'pivot selection' : 'JSON row');
    expect(MatrixItem::count())->toBe(2)->and($root->parts()->count())->toBe(0)
        ->and($root->fresh()->payload)->toBeNull()->and($root->fresh()->picks)->toBeNull();
})->with(['parts', ...MATRIX_JSON])->with(MATRIX_RELATIONS);

it('rolls back instead of storing a relation under a missing alternate key', function (string $kind, ?string $key) {
    $root = MatrixItem::create(['name' => $key]);
    $selected = MatrixItem::create(['name' => $key]);
    $form = Form::make(MatrixItem::class)->urls(fn () => ['edit' => '/matrix']);
    $form->repeater('children', 'children', fn ($row) => $row->text('name'))->relation('children');
    $input = matrixWrap('children', $selected, ['name' => 'must roll back']);
    if ($kind === 'unkeyedChildren') {
        $form->repeater($kind, 'child', fn ($row) => $row->text('name'))->relation($kind);
        $input[$kind] = $input['children'];
    } else {
        $form->relationPicker($kind, 'source', OptionSource::make(MatrixItem::class)->label('name'))->relation($kind)->multiple($kind !== 'unkeyedTarget');
        $row = ['id' => (string) $selected->id];
        $input[$kind] = $kind !== 'unkeyedTarget' ? [$row] : $row;
    }
    expect(fn () => (new FormSaver)->save($form, $root, Request::create('/', 'PUT', ['values' => $input])))
        ->toThrow(ValidationException::class);
    expect(MatrixItem::count())->toBe(2)->and($root->parts()->count())->toBe(0);
})->with(['unkeyedChildren', 'unkeyedTarget', 'unkeyedParts', 'unkeyedContainer'])->with([null, '']);
