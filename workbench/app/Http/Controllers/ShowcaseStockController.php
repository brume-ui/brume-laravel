<?php

namespace Workbench\App\Http\Controllers;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Resource\Resource;
use Workbench\App\Models\ShowcaseItem;

/**
 * 庫存調整: the small form behind Grid 示範's 「調整庫存」 row tool (a DialogForm opened per row). It is a
 * resource of its own so the dialog gets the real FormSaver and validation; it is not in the menu.
 */
class ShowcaseStockController extends Resource
{
    protected string $model = ShowcaseItem::class;

    protected string $name = '庫存';

    protected function grid(Grid $grid): void
    {
        $grid->column('name', '品名')->primary();
        $grid->column('stock', '庫存')->numeric();
    }

    protected function form(Form $form): void
    {
        $form->presentation('modal')->after(['list'])->size('sm')->recordLabel(fn (ShowcaseItem $item) => $item->name);
        $form->display('sku', '貨號');
        $form->number('stock', '庫存')->min(0)->max(99999)->required()
            ->help('儲存後列表會重新載入目前這一頁。');
    }
}
