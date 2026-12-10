<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Models\Template;
use Illuminate\Container\Attributes\Singleton;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Picks the template a client uses and fills its {{placeholders}}; every value is HTML-escaped, there is no raw output and no code, so a template can never run anything (never Blade).
 */
#[Singleton]
final class TemplateHandler
{
    /** The client's own active copy of the type + event, else the active platform default. */
    public function resolve(int $clientId, string $templateType, string $eventKey = 'document'): ?Template
    {
        $candidates = Template::query()
            ->where('template_type', $templateType)
            ->where('event_key', $eventKey)
            ->where('is_active', true)
            ->where(static function ($query) use ($clientId): void {
                $query->where('client_id', $clientId)->orWhere(static fn ($platform) => $platform->whereNull('client_id')->where('is_default', true));
            })
            ->get(['template_id', 'client_id', 'name', 'subject', 'body']);

        return $candidates->firstWhere('client_id', $clientId) ?? $candidates->first();
    }

    /**
     * Fills {{name}} / {{a.b}} with escaped values; {{#list}}…{{/list}} repeats per item (or shows once when truthy),
     * {{^name}}…{{/name}} shows when empty. Unknown names render as nothing.
     */
    public function render(string $body, array $data): string
    {
        $withSections = preg_replace_callback(
            '/\{\{([#^])\s*([\w.]+)\s*\}\}(.*?)\{\{\/\s*\2\s*\}\}/s',
            function (array $match) use ($data): string {
                $value = $this->valueOf($data, $match[2]);
                $isEmpty = $value === null || $value === false || $value === '' || $value === [] || $value === 0 || $value === 0.0;

                if ($match[1] === '^') {
                    return $isEmpty ? $this->render($match[3], $data) : '';
                }
                if ($isEmpty) {
                    return '';
                }
                if (is_array($value) && array_is_list($value)) {
                    return implode('', array_map(fn (mixed $item): string => $this->render($match[3], is_array($item) ? [...$data, ...$item] : [...$data, '.' => $item]), $value));
                }

                return $this->render($match[3], is_array($value) ? [...$data, ...$value] : $data);
            },
            $body,
        );

        return preg_replace_callback(
            '/\{\{\s*([\w.]+)\s*\}\}/',
            fn (array $match): string => htmlspecialchars((string) (is_scalar($value = $this->valueOf($data, $match[1])) ? $value : ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $withSections,
        );
    }

    private function valueOf(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (! is_array($data) || ! array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }
}
