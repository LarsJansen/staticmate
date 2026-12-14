<?php
declare(strict_types=1);

namespace StaticMate;

/**
 * Trusted, deployment-injected document policy. The published bytes and the
 * private preview can differ in representation, and share one validated input.
 */
interface ArticleDocument
{
    public function identity(): string;
    public function instructions(): string;
    public function prepare(string $path, string $document, ?string $original): string;
    public function render(string $path, string $document): string;

    /** @return list<string> Site-relative image paths used by the document. */
    public function imagePaths(string $path, string $document): array;
}
