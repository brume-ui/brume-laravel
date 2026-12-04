<?php

namespace Workbench\App\Http\Controllers;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Resource\ResourceRouteRegistrar;
use Brume\Widgets\Box;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\ProductCategory;

/**
 * 分類管理: the category tree (drag to reorder) on the left and a create form on the right, on one page.
 *
 * The form is embedded, not routed: it submits, loads options and uploads through the 分類資料 resource
 * (CategoryEntryController), whose endpoints it names explicitly. Its id must be that resource's own form
 * id, because an upload is bound to the id of the form that received it.
 */
class CategoryBoardController
{
    public function __invoke(): Page
    {
        return Page::make('分類管理')
            ->description('左邊拖曳調整分類的順序與層級，右邊新增分類；儲存後整頁重新載入，列表會出現新的分類。')
            ->row(fn (Row $row) => $row
                ->column(7, $this->tree())
                ->column(5, Box::make('新增分類', $this->form())->description('名稱必填；封面圖可以不放。')));
    }

    private function tree(): Grid
    {
        $grid = Grid::make(ProductCategory::query()->withCount('products')->treeOrder())
            ->title('分類')
            ->description('拖曳調整順序與層級（最多三層）。');
        $grid->column('name', '分類名稱')->primary();
        $grid->column('products_count', '商品數')->numeric();
        $grid->treeView('parent_id', 'position', maxDepth: 3);
        // Position and parent are written without model events: refresh the stored paths, descendants included.
        $grid->orderSaved(function (array $changedIds): void {
            ProductCategory::query()->whereKey($changedIds)->orderBy('id')->get()
                ->each(fn (ProductCategory $category) => $category->refreshTreePath());
        });

        return $grid;
    }

    private function form(): Form
    {
        $route = Route::getRoutes()->getByName('brume.category-entries.store');
        $form = Form::make(ProductCategory::class)
            ->id($route->getAction(ResourceRouteRegistrar::ACTION_KEY))
            ->name('分類')
            ->submitTo('post', route('brume.category-entries.store', [], false))
            ->optionsUrl(route('brume.category-entries.options', [], false))
            ->uploadUrl(route('brume.category-entries.upload', [], false))
            ->urls(fn (ProductCategory $saved) => [
                'list' => route('brume.category-board', [], false),
                'edit' => route('brume.product-categories.edit', ['_brume_record' => $saved->getKey()], false),
                'create' => route('brume.category-board', [], false),
            ]);
        CategoryEntryController::fields($form);

        return $form;
    }
}
