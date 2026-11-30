<?php

namespace Brume\Form\Fields;

use Brume\Uploads\UploadArchiver;
use InvalidArgumentException;

/**
 * The image options shared by the editor fields. The using class implements imagesEnabled()
 * (AcceptsImages) and imageDirectory() (the last segment of the default directory).
 */
trait HasEditorImages
{
    /** The last segment of the default upload directory: brume/{formId}/{segment}. */
    abstract protected function imageDirectory(): string;

    protected ?string $diskName = null;

    protected ?string $directoryName = null;

    protected array $accept = RichText::DEFAULT_ACCEPT;

    protected ?int $maxBytes = null;

    public function disk(string $disk): static
    {
        $this->diskName = $disk;

        return $this;
    }

    public function directory(string $directory): static
    {
        if (! UploadArchiver::isSafePath($directory)) {
            throw new InvalidArgumentException('Editor image directory must be a relative path without "." or ".." segments.');
        }
        $this->directoryName = $directory;

        return $this;
    }

    /**
     * Raster image types accepted for pasted or dropped images: a subset of image/jpeg, image/png,
     * image/gif and image/webp. SVG is never accepted; other formats (AVIF, ...) can be added later
     * deliberately, once they are verified to be decodable by the upload checks.
     */
    public function accept(array $mimes): static
    {
        if ($mimes === []) {
            throw new InvalidArgumentException('Editor image types cannot be empty; '.($this instanceof RichText ? 'use withoutImages() to disable images.' : 'leave out images() to disable them.'));
        }
        $accept = [];
        foreach ($mimes as $mime) {
            $normalized = is_string($mime) ? strtolower(trim($mime)) : '';
            if (! in_array($normalized, RichText::DEFAULT_ACCEPT, true)) {
                throw new InvalidArgumentException('Editor images must be image/jpeg, image/png, image/gif or image/webp; SVG is never accepted.');
            }
            $accept[] = $normalized;
        }
        $this->accept = array_values(array_unique($accept));

        return $this;
    }

    public function maxSize(int $kilobytes): static
    {
        if ($kilobytes < 1) {
            throw new InvalidArgumentException('Max upload size must be positive.');
        }
        $this->maxBytes = $kilobytes * 1024;

        return $this;
    }

    public function diskName(): string
    {
        return $this->diskName ?? config('brume.uploads.disk', 'public');
    }

    public function directoryFor(string $formId): string
    {
        return $this->directoryName ?? 'brume/'.$formId.'/'.$this->imageDirectory();
    }

    public function acceptedMimes(): array
    {
        return $this->accept;
    }

    public function maxBytes(): int
    {
        return $this->maxBytes ?? (int) config('brume.uploads.max_size', 10240) * 1024;
    }

    /** The `images` schema option, or nothing when images are off. */
    protected function imagesSchema(): array
    {
        return $this->imagesEnabled() ? ['images' => ['accept' => $this->acceptedMimes(), 'maxSize' => $this->maxBytes()]] : [];
    }
}
