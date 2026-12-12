<?php

namespace App\Services\Bank;

use App\Services\Images\ImageBank;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Full-text search over the bank: SQLite's FTS5 on the server, MySQL's on the
 * development machine. Everything is stored without accents or capitals.
 */
class BankIndex
{
    public const IMAGE = 'image';

    public const TOPIC = 'topic';

    public function put(string $kind, int $id, string $title, string $body): void
    {
        $this->remove($kind, $id);
        DB::table('bank_index')->insert(['kind' => $kind, 'item_id' => $id, 'title' => self::plain($title), 'body' => self::plain($body)]);
    }

    public function remove(string $kind, int $id): void
    {
        DB::table('bank_index')->where('kind', $kind)->where('item_id', $id)->delete();
    }

    /**
     * Keep only what has every word (or a word starting like it), with the
     * best match in "score", the lowest first. False when there is nothing to look for.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    public function apply(Builder $query, string $kind, string $search): bool
    {
        $words = ImageBank::words($search) ?: (preg_split('/[^a-z0-9]+/', self::plain($search), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($words === []) {
            return false;
        }

        $sqlite = DB::getDriverName() === 'sqlite';
        $match = implode(' ', array_map(fn (string $word): string => $sqlite ? "\"{$word}\"*" : "+{$word}*", $words));
        $found = DB::table('bank_index')->where('kind', $kind)->select('item_id');
        $sqlite
            // The title counts ten times what the text does.
            ? $found->selectRaw('bm25(bank_index, 0, 0, 10, 1) as score')->whereRaw('bank_index MATCH ?', [$match])
            : $found->selectRaw('-MATCH(title, body) AGAINST(? IN BOOLEAN MODE) as score', [$match])->whereRaw('MATCH(title, body) AGAINST(? IN BOOLEAN MODE)', [$match]);

        $query->joinSub($found, 'found', 'found.item_id', '=', $query->getModel()->getQualifiedKeyName());

        return true;
    }

    private static function plain(string $text): string
    {
        return Str::of($text)->ascii()->lower()->toString();
    }
}
