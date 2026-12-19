<?php

use Brume\Console\Make\ColumnGuesser;
use Brume\Tests\Support\Make\MakeStatus;

function guessColumn(array $column, array $casts = [], array $hidden = [], ?array $relation = null)
{
    $column += ['type_name' => 'varchar', 'type' => 'varchar(255)', 'nullable' => true, 'default' => null, 'comment' => null, 'generation' => null, 'auto_increment' => false];

    return (new ColumnGuesser($casts, $hidden, 'id', ['yes' => '是', 'no' => '否', 'json' => 'json todo', 'password' => 'password todo']))->guess($column, $relation);
}

it('reads MySQL columns', function (array $column, ?string $form, ?array $grid) {
    $guess = guessColumn($column);

    expect($guess->form)->toBe($form)->and($guess->grid)->toBe($grid);
})->with([
    'varchar with length and comment' => [['name' => 'code', 'type' => 'varchar(40)', 'nullable' => false, 'comment' => '品號'], "text('code', '品號')->required()->rules('max:40')", []],
    'tinyint(1)' => [['name' => 'is_on', 'type_name' => 'tinyint', 'type' => 'tinyint(1)', 'nullable' => false, 'default' => '1'], "switch('is_on', 'Is On')", ["display(fn (\$value) => \$value ? '是' : '否')"]],
    'unsigned int' => [['name' => 'stock', 'type_name' => 'int', 'type' => 'int unsigned', 'nullable' => false], "number('stock', 'Stock')->min(0)->required()", ['numeric()']],
    'decimal' => [['name' => 'price', 'type_name' => 'decimal', 'type' => 'decimal(10,2)'], "decimal('price', 'Price')->decimals(2)", ['numeric()']],
    'enum' => [['name' => 'kind', 'type_name' => 'enum', 'type' => "enum('a','it''s')", 'nullable' => false], "select('kind', 'Kind')->options(['a' => 'a', 'it\\'s' => 'it\\'s'])->required()", []],
    'longtext' => [['name' => 'body', 'type_name' => 'longtext', 'type' => 'longtext', 'nullable' => false], "textarea('body', 'Body')->required()", null],
    'mixed-case enum' => [['name' => 'state', 'type_name' => 'enum', 'type' => "enum('Draft','Published')"], "select('state', 'State')->options(['Draft' => 'Draft', 'Published' => 'Published'])", []],
    'tinyint(1) unsigned' => [['name' => 'is_on', 'type_name' => 'tinyint', 'type' => 'tinyint(1) unsigned', 'default' => '0'], "switch('is_on', 'Is On')", ["display(fn (\$value) => \$value ? '是' : '否')"]],
    'unsigned decimal' => [['name' => 'cost', 'type_name' => 'decimal', 'type' => 'decimal(8,3) unsigned'], "decimal('cost', 'Cost')->decimals(3)->min(0)", ['numeric()']],
    'double' => [['name' => 'ratio', 'type_name' => 'double', 'type' => 'double'], "number('ratio', 'Ratio')->step(0.01)", ['numeric()']],
    'time' => [['name' => 'opens', 'type_name' => 'time', 'type' => 'time'], "time('opens', 'Opens')", []],
    'year' => [['name' => 'vintage', 'type_name' => 'year', 'type' => 'year'], "year('vintage', 'Vintage')", []],
    'json' => [['name' => 'meta', 'type_name' => 'json', 'type' => 'json'], "textarea('meta', 'Meta')", null],
    'timestamp' => [['name' => 'paid_at', 'type_name' => 'timestamp', 'type' => 'timestamp'], "datetime('paid_at', 'Paid At')", []],
    'date' => [['name' => 'born_on', 'type_name' => 'date', 'type' => 'date'], "date('born_on', 'Born On')", []],
    'generated' => [['name' => 'total', 'type_name' => 'int', 'type' => 'int', 'generation' => ['type' => 'stored', 'expression' => 'a+b']], null, null],
    'quote in comment' => [['name' => 'note', 'type' => 'varchar(10)', 'comment' => "店家's 備註"], "text('note', '店家\\'s 備註')->rules('max:10')", []],
]);

it('reads PostgreSQL columns', function () {
    expect(guessColumn(['name' => 'code', 'type_name' => 'varchar', 'type' => 'character varying(40)'])->form)->toBe("text('code', 'Code')->rules('max:40')")
        ->and(guessColumn(['name' => 'is_on', 'type_name' => 'bool', 'type' => 'boolean'])->form)->toBe("switch('is_on', 'Is On')")
        ->and(guessColumn(['name' => 'meta', 'type_name' => 'jsonb', 'type' => 'jsonb'])->form)->toBe("textarea('meta', 'Meta')")
        ->and(guessColumn(['name' => 'paid_at', 'type_name' => 'timestamptz', 'type' => 'timestamp(0) with time zone'])->form)->toBe("datetime('paid_at', 'Paid At')");
});

it('prefers the model casts', function () {
    expect(guessColumn(['name' => 'status', 'type' => 'varchar(255)'], ['status' => MakeStatus::class])->form)
        ->toBe("select('status', 'Status')->options(['draft' => 'Draft', 'on_sale' => 'On Sale'])")
        ->and(guessColumn(['name' => 'flag', 'type_name' => 'integer', 'type' => 'integer'], ['flag' => 'boolean'])->form)->toBe("switch('flag', 'Flag')")
        ->and(guessColumn(['name' => 'price', 'type_name' => 'numeric', 'type' => 'numeric'], ['price' => 'decimal:3'])->form)->toBe("decimal('price', 'Price')->decimals(3)")
        ->and(guessColumn(['name' => 'tags', 'type_name' => 'text', 'type' => 'text'], ['tags' => 'array']))
        ->todo->toBe('json todo')->commented->toBeTrue();
});

it('keeps keys, timestamps and secrets out of the form', function () {
    expect(guessColumn(['name' => 'id', 'type_name' => 'bigint', 'type' => 'bigint unsigned', 'nullable' => false, 'auto_increment' => true]))
        ->form->toBeNull()->grid->toBe(['sortable()'])->isKey->toBeTrue()
        ->and(guessColumn(['name' => 'created_at', 'type_name' => 'timestamp', 'type' => 'timestamp']))
        ->form->toBeNull()->grid->toBe(['sortable()'])->trailing->toBeTrue()
        ->and(guessColumn(['name' => 'updated_at', 'type_name' => 'timestamp', 'type' => 'timestamp'])->grid)->toBeNull()
        ->and(guessColumn(['name' => 'remember_token'])->form)->toBeNull()
        ->and(guessColumn(['name' => 'password', 'nullable' => false]))
        ->form->toBe("password('password', 'Password')")->grid->toBeNull()->todo->toBe('password todo')
        ->and(guessColumn(['name' => 'password'], hidden: ['password']))
        ->form->toBe("password('password', 'Password')")->todo->toBeNull()
        ->and(guessColumn(['name' => 'two_factor_secret', 'type_name' => 'text', 'type' => 'text'], hidden: ['two_factor_secret']))
        ->form->toBeNull()->grid->toBeNull()
        ->and(guessColumn(['name' => 'created_at', 'type_name' => 'timestamp', 'type' => 'timestamp'], hidden: ['created_at'])->grid)->toBeNull();
});

it('points a foreign key at its model', function () {
    $guess = guessColumn(['name' => 'make_supplier_id', 'type_name' => 'bigint', 'type' => 'bigint unsigned', 'nullable' => false], relation: ['alias' => 'SupplierModel', 'label' => 'title']);

    expect($guess->form)->toBe("select('make_supplier_id', 'Make Supplier')->remote(OptionSource::make(SupplierModel::class)->label('title'))->required()")
        ->and($guess->usesOptionSource)->toBeTrue();
});

it('infers flat JSON defaults without touching ambiguous shapes', function () {
    $column = ['name' => 'headers', 'type_name' => 'json'];
    foreach (['{}' => 'keyValue', '["one"]' => 'list', "'{}'::jsonb" => 'keyValue'] as $default => $kind) {
        expect(guessColumn($column + ['default' => $default], ['headers' => 'array'])->form)->toStartWith($kind.'(');
    }
    expect(guessColumn($column + ['default' => '[{"secret":1}]'], ['headers' => 'array'])->commented)->toBeTrue();
});

it('maps explicit JSON shapes only with compatible casts', function () {
    $column = ['name' => 'tags', 'type_name' => 'json', 'type' => 'json', 'nullable' => true, 'default' => null, 'comment' => null];
    $guesser = new ColumnGuesser(['tags' => 'array'], [], 'id', [], ['tags' => 'list']);
    expect($guesser->guess($column)->form)->toBe("list('tags', 'Tags')");
    expect(fn () => (new ColumnGuesser(['tags' => 'object'], [], 'id', [], ['tags' => 'list']))->guess($column))->toThrow(InvalidArgumentException::class);
});
