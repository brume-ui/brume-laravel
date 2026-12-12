<?php

use Brume\Console\Make\ColumnGuesser;
use Brume\Tests\Support\Make\MakeStatus;
use Brume\Tests\Support\Make\MakeSupplier;

function guessColumn(array $column, array $casts = [], array $hidden = [], ?array $relation = null)
{
    $column += ['type_name' => 'varchar', 'type' => 'varchar(255)', 'nullable' => true, 'default' => null, 'comment' => null, 'generation' => null, 'auto_increment' => false];

    return (new ColumnGuesser($casts, $hidden, 'id', '是', '否', 'json'))->guess($column, $relation);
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
        ->and(guessColumn(['name' => 'tags', 'type_name' => 'text', 'type' => 'text'], ['tags' => 'array'])->todo)->not->toBeNull();
});

it('keeps keys, timestamps and secrets out of the form', function () {
    expect(guessColumn(['name' => 'id', 'type_name' => 'bigint', 'type' => 'bigint unsigned', 'nullable' => false, 'auto_increment' => true]))
        ->form->toBeNull()->grid->toBe(['sortable()'])->isKey->toBeTrue()
        ->and(guessColumn(['name' => 'created_at', 'type_name' => 'timestamp', 'type' => 'timestamp']))
        ->form->toBeNull()->grid->toBe(['sortable()'])->trailing->toBeTrue()
        ->and(guessColumn(['name' => 'updated_at', 'type_name' => 'timestamp', 'type' => 'timestamp'])->grid)->toBeNull()
        ->and(guessColumn(['name' => 'remember_token'])->form)->toBeNull()
        ->and(guessColumn(['name' => 'password', 'nullable' => false]))
        ->form->toBe("password('password', 'Password')")->grid->toBeNull()
        ->and(guessColumn(['name' => 'secret_code'], hidden: ['secret_code'])->grid)->toBeNull();
});

it('points a foreign key at its model', function () {
    $guess = guessColumn(['name' => 'make_supplier_id', 'type_name' => 'bigint', 'type' => 'bigint unsigned', 'nullable' => false], relation: ['model' => MakeSupplier::class, 'label' => 'title']);

    expect($guess->form)->toBe("select('make_supplier_id', 'Make Supplier')->remote(OptionSource::make(MakeSupplier::class)->label('title'))->required()")
        ->and($guess->imports)->toBe([MakeSupplier::class, 'Brume\Options\OptionSource']);
});
