<?php

use Brume\Form\Conditions;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Tests\Support\Models\CellItem;
use Illuminate\Support\Facades\Route;

class PromotionWriteResource extends Brume\Resource\Resource
{
    protected string $model = CellItem::class;

    protected function grid(Grid $grid): void
    {
        $grid->column('amount');
    }

    protected function form(Form $form): void
    {
        $form->number('amount');
        $form->text('note')->required()->enableWhen(Conditions::gte(Conditions::root('amount'), 2));
    }
}

it('preserves disabled values when a promotion changes', function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('products', PromotionWriteResource::class));
    Route::getRoutes()->refreshNameLookups();
    foreach (json_decode(file_get_contents(__DIR__.'/promotion-writes.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        $record = CellItem::create(['shop_id' => 1, 'customer' => 'Tea', 'amount' => 3, 'note' => 'before']);
        $response = $this->putJson('/products/'.$record->getKey(), ['values' => $case['values']]);
        $response->assertStatus($case['status']);
        if ($case['status'] === 422) {
            $response->assertJsonValidationErrors('note');
        }
        expect($record->fresh()->note)->toBe($case['stored']);
    }
});
