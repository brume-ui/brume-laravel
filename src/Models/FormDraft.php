<?php

namespace Brume\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One user's saved draft of a step form (`brume_form_drafts`): one per user, form and record (record_key '' in create
 * mode). Lives on the form model's connection, next to `brume_uploads`; written and read only through Brume\Form\Drafts.
 */
final class FormDraft extends Model
{
    protected $table = 'brume_form_drafts';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['values' => 'array'];
    }
}
