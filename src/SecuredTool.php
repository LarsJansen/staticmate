<?php
declare(strict_types=1);

namespace StaticMate;

use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;

final class SecuredTool extends Tool
{
    public function __construct(
        string $name,
        array $inputSchema,
        string $description,
        ToolAnnotations $annotations,
        public readonly array $securitySchemes,
        array $meta = [],
    ) {
        parent::__construct($name, null, $inputSchema, $description, $annotations,
            meta: ['securitySchemes' => $securitySchemes] + $meta);
    }

    public function jsonSerialize(): array
    {
        return parent::jsonSerialize() + ['securitySchemes' => $this->securitySchemes];
    }
}
