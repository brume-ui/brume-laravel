<?php

namespace Brume\Tests\Support\Controllers;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Resource\Resource;
use Brume\Tests\Support\Models\TreeNode;

/** A tree resource whose 新增子項 needs create, for the visibility tests. */
class VisibleTreeResource extends Resource
{
    protected string $model = TreeNode::class;

    protected string $name = '節點';

    protected function grid(Grid $grid): void
    {
        $grid->column('name')->primary();
        $grid->treeView('parent_id', 'order');
    }

    protected function form(Form $form): void
    {
        $form->text('name')->required();
        $form->number('parent_id');
    }
}
