<?php

namespace Brume\Settings;

use Brume\Form\Fields\Field;
use Brume\Form\Form;
use LogicException;

/**
 * The settings page's Form: once the built-in 後台 section is declared, a field whose full path is `brume` or starts with
 * `brume.` (the reserved prefix) is refused where it is declared, before Form's own duplicate check could answer for a built-in name.
 *
 * @internal
 */
final class SettingsFormDeclaration extends Form
{
    private bool $reserved = false;

    /** From here on, `brume.` keys belong to Brume. */
    public function reserveBrumeKeys(): static
    {
        $this->reserved = true;

        return $this;
    }

    protected function add(Field $field): Field
    {
        // Rows of a repeater or relation picker are forms of their own (no root): their names are not setting keys.
        $root = $this->root ?? $this;
        if ($root instanceof self && $root->reserved && ! $this->nested) {
            $path = $this->prefix.$field->name();
            if ($path === 'brume') {
                throw new LogicException('設定鍵「brume」是 Brume 內建設定保留的名稱，請換一個名稱。');
            }
            if (str_starts_with($path, 'brume.')) {
                throw new LogicException("設定鍵「{$path}」以 brume. 開頭，這是 Brume 內建設定保留的前綴，請換一個名稱。");
            }
        }

        return parent::add($field);
    }
}
