<?php

namespace Brume\Resource;

use Illuminate\Http\Request;

trait ShowsDetail
{
    final public function show(Request $request)
    {
        $record = $this->record($request);

        return $record === null ? $this->notFound($request) : $this->detail($request, $record);
    }
}
