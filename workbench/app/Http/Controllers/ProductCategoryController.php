<?php

namespace Workbench\App\Http\Controllers;

use Brume\Form\Form;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Grid;
use Brume\Options\OptionContext;
use Brume\Options\OptionSource;
use Brume\Resource\Resource;
use Brume\Widgets\Button;
use Brume\Widgets\DialogForm;
use Brume\Widgets\Fragment;
use Brume\Widgets\Modal;
use Brume\Widgets\Table;
use Brume\Widgets\Text;
use Illuminate\Database\Eloquent\Builder;
use Workbench\App\Models\CatalogProduct;
use Workbench\App\Models\ProductCategory;

/** 商品分類: an indented hierarchy and product reassignment with public DSL only. */
class ProductCategoryController extends Resource
{
    protected string $model = ProductCategory::class;

    protected string $name = '商品分類';

    protected function query(): Builder
    {
        return ProductCategory::query()->withCount('products')->treeOrder();
    }

    protected function grid(Grid $grid): void
    {
        $grid->title('商品分類')->description('分類以樹狀顯示層級；在編輯頁指定分類底下的商品。要調整順序請到「分類排序」。');

        // treeOrder() returns each parent right before its children, as tree() needs.
        $grid->column('name', '分類名稱')->primary()->tree('tree_depth');
        $grid->column('products_count', '商品數')->numeric();

        // 列表工具 on each row's ⋯ menu: a lazy dialog (absent while the category is empty), two links
        // (上層分類 is absent on a top-level category) and the 分類資料 form in a dialog.
        $grid->rowActions(
            Modal::make('分類商品', '分類商品')->icon('package')->size('lg')
                ->lazy(fn (ProductCategory $category) => $category->products_count > 0
                    ? route('brume.fragments.category-products', $category, false)
                    : null),
            Button::make('查看商品', fn (ProductCategory $category) => route('brume.products.index', ['filter' => ['category_id' => $category->getKey()]], false))
                ->icon('shopping-bag'),
            Button::make('上層分類', fn (ProductCategory $category) => $category->parent_id === null
                ? null
                : route('brume.product-categories.edit', $category->parent_id, false))
                ->key('parent')->icon('corner-left-up'),
            DialogForm::make('分類資料', fn (ProductCategory $category) => route('brume.category-entries.edit', $category, false))
                ->icon('pencil')->size('lg'),
        );
    }

    /** The 分類商品 dialog: the category's products, at most 20 (lazy, fetched when the dialog opens). */
    public function products(ProductCategory $category): Fragment
    {
        $products = $category->products()->orderBy('identifier')->take(20)->get();

        return Fragment::make(
            Text::make(sprintf('「%s」共有 %d 件商品。', $category->name, $category->products()->count())),
            Table::make(
                ['identifier' => '商品編號', 'name' => '名稱', 'price' => '價格'],
                $products->map(fn (CatalogProduct $product) => [
                    $product->identifier,
                    $product->name,
                    number_format((float) $product->price),
                ])->all(),
            )->align('price', 'end')->striped(),
        );
    }

    protected function form(Form $form): void
    {
        $form->text('name', '分類名稱')->required()->maxLength(80);
        $form->select('parent_id', '上層分類')->remote(
            OptionSource::make(fn (OptionContext $context) => ProductCategory::query()->treeOrder()
                ->when($context->record, fn ($query, ProductCategory $category) => $query->whereNotIn('id', [$category->getKey(), ...$category->descendantIds()])))
                ->label('name')->depth('tree_depth'),
        )->clearable()->placeholder('無（頂層）');
        $source = OptionSource::make(CatalogProduct::class)
            ->label('name')->search(['identifier', 'name'])->columns(['identifier' => '商品編號']);
        $form->relationPicker('products', '商品', $source)->relation('products')
            ->help('選入的商品會從原本的分類移過來；取消選取的商品會變成未分類，不會被刪除。');
        // Deleting a category leaves its products uncategorised (foreign key); sub-categories must go first.
        $form->deleting(fn (ProductCategory $category) => $category->children()->exists()
            ? Feedback::toast('error', "「{$category->name}」底下還有子分類，請先刪除或移走子分類。")
            : null);
    }
}
