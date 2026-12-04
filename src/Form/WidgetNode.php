<?php

namespace Brume\Form;

use Brume\Widgets\DisplayWidget;
use Closure;
use Illuminate\Database\Eloquent\Model;

/** A display widget (Alert, Callout, Markdown, Code, Table) in a form layout. It has no value and is not a field. */
class WidgetNode extends FormNode
{
    public function __construct(protected DisplayWidget $widget)
    {
        parent::__construct($widget->node()['type']);
    }

    public function mapFields(Closure $map): FormNode
    {
        return clone $this;
    }

    public function toSchema(?Model $record = null, ?Model $root = null): ?array
    {
        return $this->widget->node();
    }
}
