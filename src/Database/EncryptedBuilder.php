<?php

namespace Wazza\DbEncrypt\Database;

use Illuminate\Database\Eloquent\Builder;

/**
 * Opt-in Eloquent builder that loads the encrypted values of a whole result set together,
 * rather than with one query per model.
 *
 * Enable it on a model that uses HasEncryptedAttributes:
 *   protected static string $builder = EncryptedBuilder::class;
 *
 * A model with its own custom builder can extend this class instead.
 */
class EncryptedBuilder extends Builder
{
    /**
     * Create a collection of models from plain arrays.
     *
     * @param array $items
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function hydrate(array $items)
    {
        if (!method_exists($this->model, 'withPrefetchedEncryptedAttributes')) {
            return parent::hydrate($items);
        }

        return $this->model->withPrefetchedEncryptedAttributes(
            array_column($items, $this->model->getKeyName()),
            fn () => parent::hydrate($items)
        );
    }
}
