<?php

namespace App\Services\Topics;

use App\Exceptions\MediaRejected;
use App\Models\SavedTopic;
use App\Models\SavedTopicQuery;
use App\Services\Images\ImageBank;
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
     * Null when there is no article for it, or it was hidden from the admin.
     *
     * @throws WikipediaUnavailable when it is not saved and Wikipedia does not answer
     */
    public function find(string $query): ?SavedTopic
    {
        $saved = $this->saved($query);
        if ($saved !== null) {
            if ($saved->hidden_at !== null) {
                return null;
            }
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
        $topic = SavedTopic::query()->firstOrCreate(['source_title' => $article->title], [
            'title' => $article->title,
            'url' => $article->url,
            'blocks' => $article->blocks,
            'image_url' => $article->imageUrl,
            'image_credit' => $article->imageCredit,
        ]);
        SavedTopicQuery::query()->updateOrCreate(['query' => self::key($query)], ['saved_topic_id' => $topic->id]);
        if ($topic->hidden_at !== null) {
            return null;
        }

        if ($topic->image_path === null && $topic->image_url !== null) {
            $this->keepPicture($topic, $topic->image_url, $topic->image_credit);
        }

        return $topic;
    }

    public function has(string $query): bool
    {
        $saved = $this->saved($query);

        return $saved !== null && ($saved->image_path !== null || $saved->hidden_at !== null);
    }

    /**
     * Wikipedia's article again, as it is today, in place of what was edited.
     *
     * @return bool false when Wikipedia no longer has it
     *
     * @throws WikipediaUnavailable
     */
    public function refetch(SavedTopic $topic): bool
    {
        $this->wikipedia->forget((string) $topic->source_title);
        $article = $this->wikipedia->article((string) $topic->source_title);
        if ($article === null) {
            return false;
        }

        $topic->update(['title' => $article->title, 'url' => $article->url, 'blocks' => $article->blocks, 'edited_at' => null]);
        if ($article->imageUrl !== null) {
            $this->keepPicture($topic, $article->imageUrl, $article->imageCredit);
        }

        return true;
    }

    public function storePicture(SavedTopic $topic, string $contents): void
    {
        $disk = Storage::disk(config('printing.disk'));
        $path = "topics/{$topic->id}";
        $disk->put($path, $contents);
        try {
            $disk->put("{$path}-thumb.jpg", ImageBank::thumbnail($contents));
        } catch (MediaRejected) {
            $disk->delete("{$path}-thumb.jpg");
        }
        $topic->update(['image_path' => $path]);
        $topic->touch(); // The admin's addresses carry the date, so browsers show the new one.
    }

    public function deletePicture(SavedTopic $topic): void
    {
        if ($topic->image_path !== null) {
            Storage::disk(config('printing.disk'))->delete([$topic->image_path, "{$topic->image_path}-thumb.jpg"]);
        }
        $topic->update(['image_path' => null]);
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

        $this->storePicture($topic, $contents);
        $topic->update(['image_url' => $url, 'image_credit' => $credit]);
    }
}
