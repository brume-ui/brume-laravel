<?php

namespace Brume\Tests\Support\Controllers;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Resource\Resource;

class PermPlainResource extends Resource
{
    protected string $name = '';

    protected function grid(Grid $grid): void {}

    protected function form(Form $form): void {}
}
