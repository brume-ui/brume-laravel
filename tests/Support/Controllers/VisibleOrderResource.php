<?php

namespace Brume\Tests\Support\Controllers;

use Brume\Form\Form;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Editor;
use Brume\Grid\Grid;
use Brume\Permissions\Permission;
use Brume\Resource\Resource;
use Brume\Widgets\Button;
use Brume\Widgets\Dropdown;
use Workbench\App\Models\Order;

/**
 * Every node the serializers may leave out (create, edit, delete, export, quick create, actions with
 * and without permission(), editable columns, row and toolbar widgets), for the visibility tests.
 */
#[Permission('refund', '退款')]
#[Permission('ship', '出貨')]
class VisibleOrderResource extends Resource
{
    protected string $model = Order::class;

    protected string $name = '訂單';

    protected function grid(Grid $grid): void
    {
        $grid->column('number')->primary();
        $grid->column('status')->editable(Editor::select(Order::STATUS_LABELS));
        $grid->column('customer')->editable()->permission('ship');
        $grid->exportable();
        $grid->rowActions(
            Action::make('refund', '退款')->permission('refund')->handle(fn () => Feedback::toast('success', '已退款')),
            Action::make('note', '備註')->handle(fn () => Feedback::toast('success', '已備註')),
            Button::make('發票', fn (Order $order) => "/admin/orders/{$order->id}/invoice")->key('invoice')->permission('refund'),
            Button::make('檢視', fn (Order $order) => "/admin/orders/{$order->id}/view")->key('peek'),
        );
        $grid->batchActions(Action::make('archive', '封存')->handle(fn () => null));
        $grid->tools(
            Action::make('sync', '同步')->permission('orders.refund')->handle(fn () => Feedback::toast('success', '已同步')),
            Button::make('出貨報表', '/admin/ship-report')->permission('ship'),
            Button::make('說明', '/admin/help'),
            Dropdown::make('更多')->link('匯入紀錄', '/admin/imports')->divider()->action(Action::make('recalc', '重算')->handle(fn () => null)),
            Dropdown::make('退款工具')->permission('refund')->link('退款紀錄', '/admin/refund-log'),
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
