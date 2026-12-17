<?php

namespace Brume\Resource;

use Brume\Page\Page;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Opt in to a read-only page, declaring only the widgets this user may see. */
interface HasDetail
{
    public function detail(Request $request, Model $record): Page;

    public function show(Request $request);
}
