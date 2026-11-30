<?php

namespace Brume\Form\Fields;

/** A text editor field (rich text, Markdown) that can upload pasted or dropped images. */
interface AcceptsImages
{
    public function imagesEnabled(): bool;

    public function diskName(): string;

    public function directoryFor(string $formId): string;

    /** @return list<string> */
    public function acceptedMimes(): array;

    public function maxBytes(): int;
}
