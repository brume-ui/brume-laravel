<?php

// Host routes for the visibility tests, loaded inside the Brume project group.

use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Editor;
use Brume\Grid\Grid;
use Brume\Page\Page;
use Brume\Tests\Support\Controllers\VisibleOrderResource;
use Brume\Tests\Support\Controllers\VisibleTreeResource;
use Brume\Tests\Support\Models\SortItem;
use Brume\Widgets\Button;
use Brume\Widgets\Card;
use Brume\Widgets\Modal;
use Brume\Widgets\Text;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\Order;
use Workbench\App\Models\ShowcaseItem;

Route::brumeResource('orders', VisibleOrderResource::class)->names('brume.orders');
Route::brumeResource('nodes', VisibleTreeResource::class)->names('brume.nodes');

// A list-mode orderable grid granting update: dragging and 調整順序 need it.
Route::brumeGrid('sorts', function () {
    $grid = Grid::make(SortItem::query())->title('排序');
    $grid->column('name');
    $grid->orderable('sort');

    return $grid;
})->abilities(['update'])->name('brume.sorts');

// A page that declares view and a custom `sync` only: its grid's action defaults to desk.update,
// which the catalog lacks, so non-super users never see or run it (R2).
// Switches, a switch group and a select a view-only role may not edit: they keep a read-only display.
Route::brumeGrid('flags', function () {
    $grid = Grid::make(ShowcaseItem::query())->title('標記');
    $grid->column('name');
    $grid->column('is_active', '上架')->switch(onLabel: '上架中', offLabel: '已下架');
    $grid->column('is_new', '新品')->switch();
    $grid->column('flags', '標記')->switchGroup(['is_featured' => '精選', 'is_new' => '新品']);
    $grid->column('category', '分類')->editable(Editor::select(ShowcaseItem::CATEGORIES));
    $grid->column('is_featured', '精選')->switch()->display(fn (bool $on) => $on ? 'yes' : 'no');

    return $grid;
})->abilities(['update'])->name('brume.flags');

Route::brumePage('desk', function () {
    $grid = Grid::make(Order::class)->title('待辦');
    $grid->column('number');
    $grid->rowActions(Action::make('close', '結案')->handle(fn () => Feedback::toast('success', '已結案')));

    return Page::make('工作台')
        ->body(Button::make('同步', '/admin/desk/sync')->permission('sync'), Button::make('打開', '/admin/desk/open'))
        ->body(Card::make('卡片', Text::make('內容'))->tools(
            Modal::make('同步設定', '同步設定')->body(Text::make('設定'))->permission('desk.sync'),
            Button::make('首頁', '/admin'),
        ))
        ->body($grid);
})->permissions(['sync' => '同步'])->name('brume.desk');

// Names the catalog does not have.
Route::brumePage('broken', fn () => Page::make('壞掉')->body(
    Button::make('不存在', '/admin/x')->permission('nope'),
    Button::make('也不存在', '/admin/w')->permission('nope'),
    Button::make('留下', '/admin/y'),
))->name('brume.broken');
Route::get('plain', fn () => Page::make('一般')->body(Button::make('相對', '/admin/z')->permission('sync')))
    ->brumePermission('orders.view')->name('brume.plain');
