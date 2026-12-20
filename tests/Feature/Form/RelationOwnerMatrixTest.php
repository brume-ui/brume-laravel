<?php

use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Options\OptionSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
        $table->integer('tenant_id')->default(1);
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

class MatrixTenantRoot extends MatrixItem
{
    public function children()
    {
        return parent::children()->where('tenant_id', 1);
    }
}

it('scopes Eloquent owners and selections and rolls back a vetoed relation event', function (string $kind) {
    $root = MatrixTenantRoot::create(['name' => 'before']);
    $outside = MatrixTenantRoot::create(['tenant_id' => 2]);
    $witness = MatrixItem::create();
    $visible = MatrixItem::create(['name' => 'visible']);
    $foreign = MatrixItem::create(['tenant_id' => 2, 'name' => 'outside', 'parent_id' => $root->id]);
    $form = Form::make(MatrixTenantRoot::where('tenant_id', 1))->urls(fn () => ['edit' => '/matrix']);
    $form->text('name');
    if ($kind === 'children') {
        $form->repeater('children', 'Children', fn ($row) => $row->text('name'))->relation('children');
        $forged = matrixWrap($kind, $foreign, ['name' => 'foreign'], $foreign->id);
    } else {
        $source = OptionSource::make(fn () => MatrixItem::where('tenant_id', 1))->label('name');
        $field = $form->relationPicker($kind, 'Source', $source)->relation($kind)->multiple($kind !== 'target');
        if ($kind === 'links') {
            $field->associateBy('option_id');
        }
        if ($kind === 'target') {
            $field->extra(fn ($row) => $row->text('name'));
        }
        $forged = matrixWrap($kind, $foreign, []);
    }
    $write = fn ($owner, $input) => (new FormSaver)->save($form, $owner->fresh(), Request::create('/', 'PUT', [
        'values' => ['name' => 'after'] + $input,
    ]));
    $valid = matrixWrap($kind, $visible, in_array($kind, ['children', 'target']) ? ['name' => 'updated'] : []);
    $model = $kind === 'parts' ? MatrixPivot::class : MatrixItem::class;
    $event = in_array($kind, ['direct', 'target']) ? 'updating' : 'creating';
    $calls = 0;
    $veto = true;
    $model::$event(function () use (&$calls, &$veto, $witness) {
        $calls++;
        // This write must roll back together with the owner's changes on refusal.
        MatrixItem::whereKey($witness->id)->update(['name' => 'event']);

        return $veto ? false : null;
    });
    expect(fn () => $write($outside, $valid))->toThrow(ModelNotFoundException::class);
    expect(fn () => $write($root, $forged))->toThrow(ValidationException::class);
    expect($calls)->toBe(0);
    expect(fn () => $write($root, $valid))->toThrow(LogicException::class, 'refused');
    expect($calls)->toBe(1)->and($witness->fresh()->name)->toBeNull()
        ->and($root->fresh()->name)->toBe('before')->and(matrixRead($root->fresh(), $kind))->toBeNull();
    $veto = false;
    $write($root, $valid);
    expect($calls)->toBe(2)->and($witness->fresh()->name)->toBe('event')->and($outside->fresh()->name)->toBeNull()
        ->and($root->fresh()->name)->toBe('after')
        ->and(matrixRead($root->fresh(), $kind))->toBe($kind === 'children' ? 'updated' : $visible->id)
        ->and($foreign->fresh()->name)->toBe('outside')->and($foreign->fresh()->trashed())->toBeFalse();
})->with(MATRIX_RELATIONS);

it('honours custom pivot deleting vetoes before committing the parent', function () {
    $root = MatrixItem::create(['name' => 'before']);
    $part = MatrixItem::create();
    $root->parts()->attach($part->id);
    $form = Form::make(MatrixItem::class)->urls(fn () => ['edit' => '/matrix']);
    $form->text('name');
    matrixDeclare($form, 'parts', fn () => null);
    $save = fn () => (new FormSaver)->save($form, $root->fresh(), Request::create('/', 'PUT', [
        'values' => ['name' => 'after', 'parts' => []],
    ]));
    $veto = true;
    MatrixPivot::deleting(function () use (&$veto) {
        return $veto ? false : null;
    });
    expect(fn () => $save())->toThrow(LogicException::class, 'refused');
    expect($root->fresh()->name)->toBe('before')->and($root->parts()->count())->toBe(1);
    $veto = false;
    $save();
    expect($root->fresh()->name)->toBe('after')->and($root->parts()->count())->toBe(0);
});

it('restores a picked intermediary through Eloquent and respects a restoring veto', function () {
    $root = MatrixItem::create(['name' => 'before']);
    $part = MatrixItem::create();
    $link = $root->links()->create(['option_id' => $part->id]);
    $link->delete();
    $form = Form::make(MatrixItem::class)->urls(fn () => ['edit' => '/matrix']);
    $form->text('name');
    matrixDeclare($form, 'links', fn ($row) => $row->text('name'));
    $save = fn () => (new FormSaver)->save($form, $root->fresh(), Request::create('/', 'PUT', [
        'values' => ['name' => 'after'] + matrixWrap('links', $part, ['name' => 'extra']),
    ]));
    $events = [];
    $veto = true;
    MatrixItem::restoring(function ($record) use (&$veto, &$events) {
        $events[] = ['restoring', $record->id];

        return $veto ? false : null;
    });
    MatrixItem::restored(function ($record) use (&$events) {
        $events[] = ['restored', $record->id];
    });
    expect(fn () => $save())->toThrow(LogicException::class, 'refused');
    expect($root->fresh()->name)->toBe('before')->and($link->fresh()->trashed())->toBeTrue();
    $veto = false;
    $save();
    expect($link->fresh()->name)->toBe('extra')->and($link->fresh()->trashed())->toBeFalse()
        ->and($events)->toBe([['restoring', $link->id], ['restoring', $link->id], ['restored', $link->id]]);
});
