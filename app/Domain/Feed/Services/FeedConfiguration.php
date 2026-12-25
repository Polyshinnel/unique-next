<?php

namespace App\Domain\Feed\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class FeedConfiguration
{
    public const MAX_DEPTH = 8;

    public const MAX_OVERRIDES = 1000;

    public const MISSING = ['omit' => 'Пропустить', 'empty' => 'Записать пустое значение', 'default' => 'Подставить значение', 'error' => 'Ошибка'];

    public const FORMATS = ['text' => 'Как есть', 'number' => 'Число', 'date' => 'Дата', 'boolean' => 'Логическое значение'];

    public const UNMATCHED = ['keep' => 'Оставить исходное значение', ...self::MISSING];

    public static function matrix(): array
    {
        $pairs = [];
        foreach (range(1, 5) as $margin) {
            foreach (range(1, 5) as $liquidity) {
                $pairs[] = "M{$margin}:L{$liquidity}";
            }
        }

        return $pairs;
    }

    public static function legacyRoot(): array
    {
        return [
            'name' => 'products',
            'children' => [[
                'name' => 'product',
                'repeat' => 'products',
                'children' => [
                    ['name' => 'id', 'value' => ['source' => 'product.id']],
                    ['name' => 'name', 'value' => ['source' => 'product.name', 'missing' => 'empty']],
                ],
            ]],
        ];
    }

    public function validate(array $data): void
    {
        Validator::make($data, [
            'settings' => 'nullable|array',
            'settings.version' => 'nullable|in:1',
            'settings.declaration' => 'nullable|boolean',
            'settings.doctype' => 'nullable|array',
            'settings.doctype.mode' => 'nullable|in:none,system,public',
            'settings.doctype.system' => ['nullable', 'required_if:settings.doctype.mode,system,public', 'string', 'max:512', 'regex:~\A[-A-Za-z0-9._:/?=&%+\\#]+\z~D'],
            'settings.doctype.public' => ['nullable', 'required_if:settings.doctype.mode,public', 'string', 'max:512', 'regex:~\A[-A-Za-z0-9 ._:;/?!+*=@$,()%]+\z~D'],
            'settings.root' => 'nullable|array',
            'filters' => 'nullable|array',
            'filters.partnership' => 'nullable|array|max:5',
            'filters.partnership.*' => 'distinct|in:P1,P2,P3,P4,P5',
            'filters.matrix' => 'nullable|array|max:25',
            'filters.matrix.*' => ['string', 'distinct', 'in:'.implode(',', self::matrix())],
            'filters.activation' => 'nullable|in:any,yes,no,unset',
            'filters.category_descendants' => 'nullable|boolean',
            'filters.limit' => 'nullable|integer|min:1|max:2147483647',
            'filters.product_statuses' => 'nullable|array|max:'.self::MAX_OVERRIDES,
            'filters.product_statuses.*' => ['distinct', 'regex:/\A(?:[1-9][0-9]{0,19}|name:[^\r\n]{1,255})\z/uD'],
            ...$this->idRules('categories', 'states', 'availability', 'include', 'exclude'),
            'mapping' => 'nullable|array',
            'mapping.tables' => 'nullable|array|max:50',
            'mapping.tables.*' => 'array',
            'mapping.tables.*.key' => 'required|alpha_dash:ascii|max:64|distinct',
            'mapping.tables.*.unmatched' => 'nullable|in:'.implode(',', array_keys(self::UNMATCHED)),
            'mapping.tables.*.default' => 'nullable|string|max:65535',
            'mapping.tables.*.entries' => 'nullable|array|max:500',
            'mapping.tables.*.entries.*' => 'array',
            'mapping.tables.*.entries.*.from' => 'required|string|max:255',
            'mapping.tables.*.entries.*.to' => 'nullable|string|max:65535',
        ])->validate();

        $tables = [];
        foreach ($data['mapping']['tables'] ?? [] as $key => $table) {
            $tables[] = $table['key'];
            $seen = [];
            foreach ($table['entries'] ?? [] as $index => $entry) {
                if (isset($seen[$entry['from']])) {
                    $this->error("mapping.tables.$key.entries.$index.from", 'Исходное значение уже есть в таблице.');
                }
                $seen[$entry['from']] = true;
            }
        }

        $remaining = 300;
        $this->validateNode($data['settings']['root'] ?? self::legacyRoot(), 'settings.root', [], $tables, $remaining, 1);
    }

    private function idRules(string ...$keys): array
    {
        $rules = [];
        foreach ($keys as $key) {
            $rules["filters.$key"] = 'nullable|array|max:'.self::MAX_OVERRIDES;
            $rules["filters.$key.*"] = 'integer|min:1|distinct';
        }

        return $rules;
    }

    private function validateNode(array $node, string $path, array $context, array $tables, int &$remaining, int $depth): void
    {
        if (--$remaining < 0 || $depth > self::MAX_DEPTH) {
            $this->error($path, 'Допустимо до 300 элементов и до '.self::MAX_DEPTH.' уровней вложенности.');
        }

        Validator::make(['node' => $node], [
            'node.name' => ['required', 'string', 'max:120', 'regex:/\A[\p{L}_][\p{L}\p{M}\p{N}_.-]*\z/uD'],
            'node.repeat' => 'nullable|string|in:'.implode(',', array_keys(FeedSources::COLLECTIONS)),
            'node.limit' => 'nullable|integer|min:1|max:2147483647',
            'node.value' => 'nullable|array',
            'node.attributes' => 'nullable|array|max:40',
            'node.attributes.*' => 'array',
            'node.attributes.*.name' => ['required', 'string', 'max:120', 'distinct', 'not_in:xmlns', 'regex:/\A[\p{L}_][\p{L}\p{M}\p{N}_.-]*\z/uD'],
            'node.attributes.*.value' => 'required|array',
            'node.children' => 'nullable|array|max:300',
            'node.children.*' => 'array',
        ])->after(function ($validator) use ($path): void {
            if ($validator->errors()->isNotEmpty()) {
                $errors = [];
                foreach ($validator->errors()->messages() as $key => $messages) {
                    $errors[$path.substr($key, 4)] = $messages;
                }
                throw ValidationException::withMessages($errors);
            }
        })->validate();

        $repeat = $node['repeat'] ?? null;
        if ($repeat !== null && $repeat !== '') {
            if ($depth === 1 || in_array($repeat, $context, true) || ! isset(FeedSources::collections($context)[$repeat])) {
                $this->error($path.'.repeat', 'Коллекция недоступна на этом уровне.');
            }
            $context[] = $repeat;
        }

        if ($node['value'] ?? []) {
            $this->validateValue($node['value'], $path.'.value', $context, $tables);
        }
        foreach ($node['attributes'] ?? [] as $key => $attribute) {
            $this->validateValue($attribute['value'], "$path.attributes.$key.value", $context, $tables, true);
        }
        foreach ($node['children'] ?? [] as $key => $child) {
            $this->validateNode($child, "$path.children.$key", $context, $tables, $remaining, $depth + 1);
        }
    }

    private function validateValue(array $value, string $path, array $context, array $tables, bool $isAttribute = false): void
    {
        $sources = array_merge(...array_values(FeedSources::options($context)));
        $validator = Validator::make($value, [
            'source' => [($isAttribute ? 'required' : 'nullable'), 'string', 'in:'.implode(',', array_keys($sources))],
            'constant' => 'nullable|string|max:65535',
            'map' => ['nullable', 'string', Rule::in($tables)],
            'required' => 'nullable|boolean',
            'missing' => 'nullable|in:'.implode(',', array_keys(self::MISSING)),
            'default' => 'nullable|string|max:65535',
            'max_length' => 'nullable|integer|min:1|max:65535',
            'format' => 'nullable|in:'.implode(',', array_keys(self::FORMATS)),
            'decimals' => 'nullable|integer|min:0|max:12',
            'decimal_separator' => 'nullable|in:.,comma',
            'date_format' => ['nullable', 'string', 'max:80', 'regex:/\A[A-Za-z0-9 .:\/+,\\\\_-]+\z/D'],
            'true_value' => 'nullable|string|max:255',
            'false_value' => 'nullable|string|max:255',
            'html' => 'nullable|in:keep,strip,cdata',
        ]);

        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->errors()->messages() as $key => $messages) {
                $errors["$path.$key"] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }

        if ($isAttribute && ($value['html'] ?? null) === 'cdata') {
            $this->error($path.'.html', 'CDATA доступен только для текста элемента.');
        }
    }

    private function error(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
