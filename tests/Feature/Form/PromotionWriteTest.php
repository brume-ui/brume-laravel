<?php

use Brume\Form\Conditions;
use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Tests\Support\Models\CellItem;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

it('preserves disabled values when a promotion changes', function () {
    foreach (json_decode(file_get_contents(__DIR__.'/promotion-writes.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        $record = CellItem::create(['shop_id' => 1, 'customer' => 'Tea', 'amount' => 3, 'note' => 'before']);
        $form = Form::make(CellItem::class)->urls(fn () => ['edit' => '/cells/1']);
        $form->number('amount');
        $form->text('note')->required()->enableWhen(Conditions::gte(Conditions::root('amount'), 2));
        $status = 200;
        try {
            (new FormSaver)->save($form, $record, Request::create('/', 'PUT', ['values' => $case['values']]));
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('note');
            $status = 422;
        }
        expect($status)->toBe($case['status'])->and($record->fresh()->note)->toBe($case['stored']);
    }
});
