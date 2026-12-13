<?php

namespace FriendsOfBotble\Comment\Support;

use Botble\Base\Contracts\BaseModel;
use Botble\Captcha\Facades\Captcha;
use FriendsOfBotble\Comment\Enums\CommentStatus;
use FriendsOfBotble\Comment\Models\Comment;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CommentHelper
{
    public const PENDING_COUNT_CACHE_KEY = 'fob_comment.pending_count';

    public const PENDING_COUNT_CACHE_TTL = 60;

    public static function getPendingCount(): int
    {
        return (int) Cache::remember(
            self::PENDING_COUNT_CACHE_KEY,
            self::PENDING_COUNT_CACHE_TTL,
            fn () => Comment::query()->where('status', CommentStatus::PENDING)->count()
        );
    }

    public static function forgetPendingCount(): void
    {
        Cache::forget(self::PENDING_COUNT_CACHE_KEY);
    }

    public static function isEnableReCaptcha(): bool
    {
        return is_plugin_active('captcha') && setting('fob_comment_enable_recaptcha', false) && Captcha::isEnabled();
    }

    public static function commentMustBeModerated(): bool
    {
        return setting('fob_comment_comment_moderation', false);
    }

    public static function getCommentOrder(): string
    {
        $order = setting('fob_comment_comment_order', 'asc');

        if (! in_array($order, ['asc', 'desc'])) {
            $order = 'asc';
        }

        return $order;
    }

    public static function isShowCommentCookieConsent(): bool
    {
        return setting('fob_comment_show_comment_cookie_consent', true);
    }

    public static function isAutoFillCommentForm(): bool
    {
        return setting('fob_comment_auto_fill_comment_form', true);
    }

    public static function isShowWebsiteField(): bool
    {
        return setting('fob_comment_show_website_field', true);
    }

    public static function isDisplayAdminBadge(): bool
    {
        return setting('fob_comment_display_admin_badge', true);
    }

    public static function isEmailOptional(): bool
    {
        return setting('fob_comment_email_optional', false);
    }

    public static function getRateLimitSeconds(): int
    {
        return (int) setting('fob_comment_rate_limit_seconds', 15);
    }

    /**
     * Most links a front comment may contain. 0 means no limit; a blank value keeps the default.
     */
    public static function getMaxLinks(): int
    {
        $maxLinks = setting('fob_comment_max_links');

        return $maxLinks === null || $maxLinks === '' ? 2 : max(0, (int) $maxLinks);
    }

    /**
     * A link starts with http(s):// or www. - "https://www." is one link, not two.
     */
    public static function countLinks(string $text): int
    {
        return preg_match_all('/https?:\/\/(?:www\.)?|\bwww\./i', $text);
    }

    /**
     * Keywords saved by the tag input as [{"value": "casino"}, ...], like the contact plugin.
     * A value saved as plain text is read as a comma or line separated list.
     */
    public static function getBlacklistKeywords(): array
    {
        $value = trim((string) setting('fob_comment_blacklist_keywords', ''));

        if ($value === '') {
            return [];
        }

        $keywords = json_decode($value, true);

        if (! is_array($keywords)) {
            $keywords = preg_split('/[,\r\n]+/', $value);
        }

        return collect($keywords)
            ->map(fn ($keyword) => trim((string) (is_array($keyword) ? ($keyword['value'] ?? '') : $keyword)))
            ->filter()
            ->unique(fn (string $keyword) => mb_strtolower($keyword))
            ->values()
            ->all();
    }

    /**
     * The first blacklisted keyword found in the text, case-insensitively. A keyword that starts
     * or ends with a letter or digit must not be part of a longer word on that side ("bet" does
     * not match "better"); one that starts or ends with punctuation (".ru") matches anywhere.
     */
    public static function findBlacklistKeyword(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }

        foreach (self::getBlacklistKeywords() as $keyword) {
            $pattern = (preg_match('/^[\p{L}\p{N}_]/u', $keyword) ? '(?<![\p{L}\p{N}_])' : '')
                . preg_quote($keyword, '/')
                . (preg_match('/[\p{L}\p{N}_]$/u', $keyword) ? '(?![\p{L}\p{N}_])' : '');

            if (preg_match('/' . $pattern . '/iu', $text)) {
                return $keyword;
            }
        }

        return null;
    }

    public static function isAllowAuthorDelete(): bool
    {
        return setting('fob_comment_allow_author_delete', false);
    }

    public static function isGuestCommentDisabled(): bool
    {
        return setting('fob_comment_disable_guest_comment', false);
    }

    public static function getAvailableAuthGuards(): array
    {
        $guards = array_keys(config('auth.guards', []));
        $excludedGuards = ['web', 'api', 'sanctum'];

        return array_values(array_filter($guards, fn ($guard) => ! in_array($guard, $excludedGuards)));
    }

    public static function hasMultipleAuthGuards(): bool
    {
        return count(self::getAvailableAuthGuards()) > 0;
    }

    public static function getAuthorizedUser(): ?Authenticatable
    {
        // Get all configured guards except web and api
        $guards = array_keys(config('auth.guards', []));
        $excludedGuards = ['web', 'api', 'sanctum'];

        foreach ($guards as $guard) {
            if (in_array($guard, $excludedGuards)) {
                continue;
            }

            if (auth($guard)->check()) {
                return auth($guard)->user();
            }
        }

        return null;
    }

    public static function preparedDataForFill(): array
    {
        if (! CommentHelper::isAutoFillCommentForm()) {
            return [];
        }

        $data = [];

        $user = self::getAuthorizedUser();

        if ($user instanceof Model) {
            $data['name'] = $user->name;
            $data['email'] = $user->email;
        }

        return apply_filters('fob_comment_prepare_comment_data', $data);
    }

    public static function getCommentsCount(BaseModel $reference): int
    {
        $counter = app('fob.comments.counter');

        if (isset($counter[$reference::class][$reference->getKey()])) {
            return $counter[$reference::class][$reference->getKey()];
        }

        $counter = static::loadCommentsCount([$reference]);

        return $counter[$reference::class][$reference->getKey()] ?? 0;
    }

    /**
     * Count for a page whose comments are linked by URL only, matching the comment list,
     * which loads those comments by reference_url.
     */
    public static function getCommentsCountByUrl(string $url): int
    {
        return Comment::query()
            ->where('reference_url', $url)
            ->where('status', CommentStatus::APPROVED)
            ->count();
    }

    public static function loadCommentsCount(Collection|array $collect): array
    {
        $counter = app('fob.comments.counter');

        // empty() is never true for a Collection object, and with no references the
        // query below would count the approved comments of every reference on the site.
        if (collect($collect)->isEmpty()) {
            return $counter;
        }

        $query = Comment::query();

        $query
            ->select(['reference_type', 'reference_id', DB::raw('count(*) as total')])
            ->where('status', CommentStatus::APPROVED)
            // Grouped, otherwise the status check is OR-ed with the references instead of applied to them.
            ->where(function (Builder $query) use ($collect): void {
                foreach ($collect as $reference) {
                    $query->orWhere(function (Builder $query) use ($reference): void {
                        $query
                            ->where('reference_type', $reference::class)
                            ->where('reference_id', $reference->getKey());
                    });
                }
            });

        $query->groupBy(['reference_type', 'reference_id']);

        $result = $query->get();

        foreach ($result as $item) {
            $counter[$item->reference_type][$item->reference_id] = $item->total;
        }

        app()->instance('fob.comments.counter', $counter);

        return $counter;
    }
}
