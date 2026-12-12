<?php

namespace App\Services\Topics;

use App\Exceptions\MediaRejected;
use App\Models\SavedTopic;
use App\Models\SavedTopicQuery;
use App\Services\Images\WikimediaClient;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Articles already asked for, with their pictures. Wikipedia is only asked for
 * new topics: the saved ones stay as they are.
 */
class TopicBank
{
    public function __construct(
        private WikipediaClient $wikipedia,
        private WikimediaClient $wikimedia,
    ) {}

    /**
     * Null when there is no article for it.
     *
     * @throws WikipediaUnavailable when it is not saved and Wikipedia does not answer
     */
    public function find(string $query): ?SavedTopic
    {
        $saved = $this->saved($query);
        if ($saved !== null) {
            if ($saved->image_path === null && $saved->image_url !== null) {
                $this->keepPicture($saved, $saved->image_url, $saved->image_credit);
            }

            return $saved;
        }

        $article = $this->wikipedia->article($query);
        if ($article === null) {
            return null;
        }

        // Another way of asking for one already saved leaves it as it is.
        $topic = SavedTopic::query()->firstOrCreate(['title' => $article->title], [
            'url' => $article->url,
            'blocks' => $article->blocks,
            'image_url' => $article->imageUrl,
            'image_credit' => $article->imageCredit,
        ]);
        SavedTopicQuery::query()->updateOrCreate(['query' => self::key($query)], ['saved_topic_id' => $topic->id]);

        if ($topic->image_path === null && $topic->image_url !== null) {
            $this->keepPicture($topic, $topic->image_url, $topic->image_credit);
        }

        return $topic;
    }

    public function has(string $query): bool
    {
        return $this->saved($query)?->image_path !== null;
    }

    private function saved(string $query): ?SavedTopic
    {
        return SavedTopicQuery::query()->with('topic')->where('query', self::key($query))->first()?->topic;
    }

    /**
     * "Benito Juárez" and "benito juarez" are the same request.
     */
    private static function key(string $query): string
    {
        return Str::of($query)->lower()->ascii()->squish()->limit(100, '')->toString();
    }

    /**
     * When it cannot be downloaded the sheet goes without it and the next request tries again.
     */
    private function keepPicture(SavedTopic $topic, string $url, ?string $credit): void
    {
        try {
            $contents = $this->wikimedia->fetch($url);
        } catch (MediaRejected) {
            return;
        }

        $path = "topics/{$topic->id}";
        Storage::disk(config('printing.disk'))->put($path, $contents);
        $topic->update(['image_url' => $url, 'image_credit' => $credit, 'image_path' => $path]);
    }
}
