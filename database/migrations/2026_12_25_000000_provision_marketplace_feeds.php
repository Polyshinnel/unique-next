<?php

use App\Domain\Feed\Models\Feed;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            foreach ([
                'ProStanki' => ['ProStanki', 40],
                'tradedir' => ['TradeDir', null],
                'regtorg' => ['РегТорг', null],
            ] as $identifier => [$name, $interval]) {
                $feed = Feed::query()->where('identifier', $identifier)->lockForUpdate()->first();
                if ($feed && ($feed->settings || $feed->filters || $feed->mapping)) {
                    continue;
                }

                $feed ??= new Feed([
                    'identifier' => $identifier,
                    'name' => $name,
                    'is_active' => true,
                    'interval_minutes' => $interval,
                ]);

                $prostanki = $identifier === 'ProStanki';
                $feed->fill([
                    'format' => 'yml',
                    'settings' => [
                        'version' => 1,
                        'declaration' => true,
                        'doctype' => $prostanki ? ['mode' => 'none'] : ['mode' => 'system', 'system' => 'shops.dtd'],
                        'root' => $this->root($prostanki),
                    ],
                    'filters' => ['product_statuses' => ['name:В продаже'], 'limit' => 10],
                    'mapping' => ['tables' => [[
                        'key' => 'availability',
                        'unmatched' => 'empty',
                        'entries' => [
                            ['from' => 'В наличии', 'to' => 'true'],
                            ['from' => 'Под заказ', 'to' => 'false'],
                        ],
                    ]]],
                ])->save();
            }
        });
    }

    public function down(): void
    {
        // Keep feed URLs, published files and any settings edited since provisioning.
    }

    private function root(bool $prostanki): array
    {
        $shop = $prostanki ? [] : [
            $this->fixed('name', 'ЮНИК С'),
            $this->fixed('company', 'ЮНИК С'),
            $this->binding('url', 'system.url'),
            [
                'name' => 'currencies',
                'children' => [[
                    'name' => 'currency',
                    'attributes' => [$this->fixed('id', 'RUB'), $this->fixed('rate', '1')],
                ]],
            ],
        ];

        return [
            'name' => 'yml_catalog',
            'attributes' => [$this->binding('date', 'system.date', [
                'format' => 'date', 'date_format' => 'Y-m-d H:i', 'required' => true,
            ])],
            'children' => [[
                'name' => 'shop',
                'children' => [
                    ...$shop,
                    [
                        'name' => 'categories',
                        'children' => [[
                            ...$this->binding('category', 'category.name', ['required' => true]),
                            'repeat' => 'categories',
                            'attributes' => [
                                $this->binding('id', 'category.id', ['required' => true]),
                                $this->binding('parentId', 'category.parent_id', $prostanki ? ['missing' => 'omit'] : []),
                            ],
                        ]],
                    ],
                    ['name' => 'offers', 'children' => [$this->offer($prostanki)]],
                ],
            ]],
        ];
    }

    private function offer(bool $prostanki): array
    {
        $title = $this->binding('name', 'product.title', ['required' => true, 'max_length' => $prostanki ? 140 : 120]);
        $category = $this->binding('categoryId', 'category.id', ['required' => true]);
        $price = $this->binding('price', 'product.price', ['required' => true, 'format' => 'number', 'decimals' => 2]);
        $currency = $this->fixed('currencyId', 'RUB');
        $vendor = $this->binding('vendor', 'product.vendor');
        $pictures = [...$this->binding('picture', 'photo.url'), 'repeat' => 'photos', 'limit' => 10];
        $description = $this->binding('description', 'product.main_characteristics', [
            'html' => $prostanki ? 'strip' : 'cdata', 'required' => true,
        ]);

        return [
            'name' => 'offer',
            'repeat' => 'products',
            'attributes' => [
                $this->binding('id', 'product.id', ['required' => true]),
                $this->binding('available', 'product.availability', ['map' => 'availability', 'missing' => 'empty']),
            ],
            'children' => $prostanki ? [
                $title,
                $category,
                $price,
                $currency,
                $vendor,
                $this->binding('country_of_origin', 'product.country'),
                $pictures,
                $description,
            ] : [
                $this->binding('url', 'product.url', ['max_length' => 512]),
                $price,
                $currency,
                $category,
                $pictures,
                $title,
                $description,
                $vendor,
                $this->binding('vendorCode', 'product.sku', ['max_length' => 25]),
                $this->binding('model', 'product.model'),
            ],
        ];
    }

    private function binding(string $name, string $source, array $settings = []): array
    {
        return ['name' => $name, 'value' => ['source' => $source, ...$settings]];
    }

    private function fixed(string $name, string $value): array
    {
        return $this->binding($name, 'constant', ['constant' => $value]);
    }
};
