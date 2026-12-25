<?php

namespace App\Filament\Resources\Feeds\Pages;

use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedAssortment;
use App\Domain\Feed\Services\FeedConfiguration;
use App\Domain\Feed\Services\FeedFormats;
use App\Domain\Feed\Services\FeedRenderException;
use App\Domain\Feed\Services\XmlFeedGenerator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait InteractsWithFeedBuilder
{
    #[Locked]
    public array $feedPreview = [];

    #[Locked]
    public array $feedCount = [];

    public function searchFeedProducts(string $term = '', int $page = 1, array $ids = []): array
    {
        $this->authorizeAccess();
        abort_if(FeedFormats::isFixed($this->data['format'] ?? null), 404);
        Validator::make(['ids' => $ids], ['ids' => 'array|max:20', 'ids.*' => 'integer|min:1'])->validate();

        return app(FeedAssortment::class)->search($term, $page, $ids);
    }

    public function countFeedAssortment(): void
    {
        $this->authorizeAccess();
        abort_if(FeedFormats::isFixed($this->data['format'] ?? null), 404);
        $filters = $this->data['filters'] ?? [];

        try {
            app(FeedConfiguration::class)->validate(['filters' => $filters]);
            $total = app(FeedAssortment::class)->query($filters)->count();
            $this->feedCount = ['matching' => $total, 'selected' => min($total, $filters['limit'] ?? PHP_INT_MAX)];
        } catch (ValidationException $exception) {
            $this->feedCount = ['errors' => $this->feedErrors($exception)];
        }
    }

    public function previewFeed(): void
    {
        $this->authorizeAccess();
        abort_if(FeedFormats::isFixed($this->data['format'] ?? null), 404);

        try {
            $input = Validator::make($this->data ?? [], [
                'preview_sample' => 'nullable|integer|min:1|max:10',
                'preview_product' => 'nullable|integer|min:1',
            ])->validate();
            $feed = new Feed($this->data ?? []);
            $this->feedPreview = app(XmlFeedGenerator::class)->preview(
                $feed,
                (int) ($input['preview_sample'] ?? 3),
                isset($input['preview_product']) ? (int) $input['preview_product'] : null,
            );
        } catch (ValidationException $exception) {
            $this->feedPreview = ['errors' => $this->feedErrors($exception)];
        } catch (FeedRenderException $exception) {
            $this->feedPreview = ['errors' => [$exception->getMessage()]];
        }
    }

    protected function validateFeedConfiguration(array $data): array
    {
        if (FeedFormats::isFixed($data['format'] ?? null)) {
            return [...$data, 'settings' => null, 'filters' => null, 'mapping' => null];
        }

        try {
            app(FeedConfiguration::class)->validate(array_intersect_key($this->data ?? [], array_flip(['settings', 'filters', 'mapping'])));
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $key => $messages) {
                $errors["data.$key"] = $messages;
            }
            $this->feedPreview = ['errors' => $this->feedErrors($exception)];

            throw ValidationException::withMessages($errors);
        }

        $data['settings']['version'] = 1;

        return $data;
    }

    private function feedErrors(ValidationException $exception): array
    {
        $errors = [];
        foreach ($exception->errors() as $key => $messages) {
            $errors[] = $key.' — '.implode(' ', $messages);
        }

        return $errors;
    }
}
