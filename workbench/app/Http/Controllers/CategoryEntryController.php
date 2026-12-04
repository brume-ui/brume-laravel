<?php

namespace Workbench\App\Http\Controllers;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Options\OptionContext;
use Brume\Options\OptionSource;
use Brume\Resource\Resource;
use Workbench\App\Models\ProductCategory;

/**
 * 分類資料: the endpoints behind the form on 分類管理 (store, remote options, upload). It is a resource
 * of its own so the page's form gets the real FormSaver, validation and upload handling; it is not in the
 * menu. 商品分類 keeps its own form.
 */
class CategoryEntryController extends Resource
{
    protected string $model = ProductCategory::class;

    protected string $name = '分類';

    protected function grid(Grid $grid): void
    {
        $grid->column('name', '分類名稱')->primary();
    }

    protected function form(Form $form): void
    {
        self::fields($form);
    }

    /** The fields, shared with the form embedded on 分類管理 so both sides declare the same ones. */
    public static function fields(Form $form): void
    {
        $form->text('name', '分類名稱')->required()->maxLength(80)->unique();
        $form->select('parent_id', '上層分類')->remote(
            OptionSource::make(fn (OptionContext $context) => ProductCategory::query()->treeOrder())
                ->label('name')->depth('tree_depth'),
        )->clearable()->placeholder('無（頂層）');
        $form->image('cover', '封面圖');
        $form->editor('notes', '分類說明')->height(220);
        $form->map('place', '代表位置', 'map_lat', 'map_lng');
    }
}
