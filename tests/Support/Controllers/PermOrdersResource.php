<?php

namespace Brume\Tests\Support\Controllers;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Permissions\Permission;
use Brume\Resource\Resource;

/** A resource that declares a custom ability and its own label, for the permission catalog tests. */
#[Permission('refund', '退款')]
#[Permission('ship', '出貨')]
class PermOrdersResource extends Resource
{
    protected string $name = '訂單';

    protected function grid(Grid $grid): void {}

    protected function form(Form $form): void {}
}
