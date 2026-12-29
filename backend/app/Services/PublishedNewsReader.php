<?php

namespace App\Services;

use App\Models\NewsArticle;
use Illuminate\Support\Facades\DB;

/** Reads a public article together with its content, always from one committed version. */
class PublishedNewsReader
{
    /**
     * Publication, blocks and images come from separate queries: without a shared snapshot, an
     * edit committed between them would expose the content of a draft. Callers use storage only
     * after this returns, with the transaction already closed.
     */
    public function find(string $slug): NewsArticle
    {
        // Explicit, so it does not depend on the server default. It only applies to the next
        // transaction; an ambient one keeps its own isolation.
        if (DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        }

        return DB::transaction(function () use ($slug): NewsArticle {
            $article = NewsArticle::query()
                ->effectivelyPublished()
                ->where('slug', $slug)
                ->firstOrFail();

            return $article->usesBlocks() ? $article->load(['blocks', 'images']) : $article;
        });
    }
}
