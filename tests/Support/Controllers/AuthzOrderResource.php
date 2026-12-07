<?php

namespace Brume\Tests\Support\Controllers;

use Brume\Form\Form;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Editor;
use Brume\Grid\Grid;
use Brume\Permissions\Permission;
use Brume\Resource\Resource;
use Workbench\App\Models\Order;

/** A resource with every endpoint in use (cells, export, an action, quick create, delete), for the route authorization tests. */
#[Permission('refund', '退款')]
class AuthzOrderResource extends Resource
{
    protected string $model = Order::class;

    protected string $name = '訂單';

    protected function grid(Grid $grid): void
    {
        $grid->column('number')->primary();
        $grid->column('status')->editable(Editor::select(Order::STATUS_LABELS));
        $grid->exportable();
        $grid->rowActions(
            Action::make('ship', '出貨')->handle(fn () => Feedback::toast('success', '已出貨')),
            Action::make('refund', '退款')->handle(fn () => Feedback::toast('success', '已退款')),
        );
    }

    protected function form(Form $form): void
    {
        $form->text('number')->required();
        $form->text('customer')->required();
        $form->number('amount')->default(1);
        $form->hidden('status')->default('pending');
        $form->hidden('category')->default('家居');
    }

    protected function quickCreate(Form $form): void
    {
        $form->text('number')->required();
        $form->text('customer')->required();
    }
}
