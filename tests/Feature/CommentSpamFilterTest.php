<?php

namespace FriendsOfBotble\Comment\Tests\Feature;

use Botble\ACL\Models\User;
use Botble\ACL\Services\ActivateUserService;
use Botble\Page\Models\Page;
use Botble\Setting\Facades\Setting;
use FriendsOfBotble\Comment\Enums\CommentStatus;
use FriendsOfBotble\Comment\Models\Comment;
use FriendsOfBotble\Comment\Support\CommentHelper;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Paid captcha solvers get link spam past reCAPTCHA, so front comments and replies are also
 * checked for the number of links and for blacklisted keywords. Admin comments are not.
 */
class CommentSpamFilterTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(Comment::class)) {
            $this->markTestSkipped('The fob-comment plugin is not active.');
        }

        Setting::set([
            'enable_captcha' => false,
            'enable_math_captcha' => false,
            'fob_honeypot_enabled' => false,
            'email_rules_strict' => false,
            'email_rules_dns' => false,
            'email_rules_spoof' => false,
            'fob_comment_enable_recaptcha' => false,
            'fob_comment_rate_limit_seconds' => 0,
            'fob_comment_max_links' => 2,
            'fob_comment_blacklist_keywords' => json_encode([['value' => 'casino'], ['value' => 'pages.dev']]),
        ]);
    }

    public function test_it_rejects_a_comment_with_more_links_than_allowed(): void
    {
        $content = 'Visit https://a.example, http://b.example and www.c.example now';

        $this->postComment(['content' => $content])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');

        $this->assertFalse(Comment::query()->where('content', $content)->exists());
    }

    public function test_it_accepts_a_comment_with_links_up_to_the_limit(): void
    {
        $this->postComment(['content' => 'See https://a.example and https://b.example for details'])
            ->assertOk()
            ->assertJsonPath('error', false);
    }

    public function test_a_link_with_www_counts_once(): void
    {
        $this->assertSame(2, CommentHelper::countLinks('https://www.a.example and http://www.b.example'));
        $this->assertSame(3, CommentHelper::countLinks('HTTPS://a.example, www.b.example and http://c.example'));

        $this->postComment(['content' => 'See https://www.a.example and https://www.b.example'])
            ->assertOk()
            ->assertJsonPath('error', false);
    }

    public function test_a_blank_link_limit_keeps_the_default(): void
    {
        Setting::set('fob_comment_max_links', '');

        $this->assertSame(2, CommentHelper::getMaxLinks());

        $this->postComment(['content' => 'https://a.example https://b.example https://c.example'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');
    }

    public function test_zero_means_no_link_limit(): void
    {
        Setting::set('fob_comment_max_links', 0);

        $this->postComment(['content' => str_repeat('https://a.example ', 6)])
            ->assertOk()
            ->assertJsonPath('error', false);
    }

    public function test_it_rejects_a_blacklisted_keyword_in_the_content(): void
    {
        $this->postComment(['content' => 'The best CASINO bonus of the year'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['content' => trans('plugins/fob-comment::comment.front.blacklisted_keyword')]);

        $this->assertFalse(Comment::query()->where('content', 'The best CASINO bonus of the year')->exists());
    }

    public function test_a_keyword_with_punctuation_at_its_edge_matches_inside_a_host(): void
    {
        Setting::set('fob_comment_blacklist_keywords', json_encode([['value' => '.pages.dev'], ['value' => '.ru']]));

        $this->assertSame('.pages.dev', CommentHelper::findBlacklistKeyword('https://slot-monster-24.pages.dev/'));
        $this->assertSame('.ru', CommentHelper::findBlacklistKeyword('mail me at spam.ru'));
        $this->assertNull(CommentHelper::findBlacklistKeyword('a rule'));
    }

    public function test_it_rejects_a_blacklisted_keyword_in_the_name_email_or_website(): void
    {
        $this->postComment(['name' => 'casino-Loorry'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $this->postComment(['email' => 'casino@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->postComment(['website' => 'https://slot-monster-24.pages.dev/'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('website');
    }

    public function test_a_keyword_only_matches_whole_words(): void
    {
        $this->postComment(['content' => 'Casinos and solcasino are different words'])
            ->assertOk()
            ->assertJsonPath('error', false);
    }

    public function test_a_reply_is_filtered_too(): void
    {
        $page = Page::query()->create(['name' => 'Comment spam filter test', 'content' => '']);

        $parent = Comment::query()->create([
            'name' => 'Parent',
            'email' => 'parent@example.com',
            'content' => 'Parent comment',
            'status' => CommentStatus::APPROVED,
            'reference_type' => $page::class,
            'reference_id' => $page->getKey(),
            'reference_url' => url('fob-comment-spam-test'),
            'ip_address' => '127.0.0.1',
        ]);

        $this
            ->postJson(route('fob-comment.public.comments.reply', $parent->getKey()), [
                'name' => 'Tester',
                'email' => 'tester@example.com',
                'content' => 'https://a.example https://b.example https://c.example',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');

        $this->assertFalse(Comment::query()->where('reply_to', $parent->getKey())->exists());
    }

    public function test_it_reads_the_tag_input_format_and_ignores_bad_values(): void
    {
        Setting::set('fob_comment_blacklist_keywords', json_encode([['value' => ' Bet '], ['value' => ''], ['value' => 'bet']]));
        $this->assertSame(['Bet'], CommentHelper::getBlacklistKeywords());
        $this->assertSame('Bet', CommentHelper::findBlacklistKeyword('place a bet today'));
        $this->assertNull(CommentHelper::findBlacklistKeyword('a better day'));

        Setting::set('fob_comment_blacklist_keywords', "casino, poker\nslots");
        $this->assertSame(['casino', 'poker', 'slots'], CommentHelper::getBlacklistKeywords());

        Setting::set('fob_comment_blacklist_keywords', '');
        $this->assertSame([], CommentHelper::getBlacklistKeywords());
    }

    public function test_the_settings_page_shows_and_saves_the_spam_filter(): void
    {
        $user = $this->createAdmin();

        $this->actingAs($user)
            ->get(route('fob-comment.settings'))
            ->assertOk()
            ->assertSee('name="fob_comment_max_links"', false)
            ->assertSee('name="fob_comment_blacklist_keywords"', false)
            ->assertSee('tagify.js', false);

        $keywords = json_encode([['value' => 'slots'], ['value' => 'web.app']]);

        $this->actingAs($user)
            ->put(route('fob-comment.settings.update'), [
                'fob_comment_comment_order' => 'asc',
                'fob_comment_avatar_provider' => 'gravatar',
                'fob_comment_max_links' => 1,
                'fob_comment_blacklist_keywords' => $keywords,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, CommentHelper::getMaxLinks());
        $this->assertSame(['slots', 'web.app'], CommentHelper::getBlacklistKeywords());

        $this->actingAs($user)
            ->put(route('fob-comment.settings.update'), [
                'fob_comment_comment_order' => 'asc',
                'fob_comment_avatar_provider' => 'gravatar',
                'fob_comment_max_links' => -1,
            ])
            ->assertSessionHasErrors('fob_comment_max_links');
    }

    public function test_an_admin_reply_is_not_filtered(): void
    {
        $user = $this->createAdmin();
        $page = Page::query()->create(['name' => 'Comment spam filter admin test', 'content' => '']);

        $parent = Comment::query()->create([
            'name' => 'Parent',
            'email' => 'parent@example.com',
            'content' => 'Parent comment',
            'status' => CommentStatus::APPROVED,
            'reference_type' => $page::class,
            'reference_id' => $page->getKey(),
            'reference_url' => url('fob-comment-spam-test'),
            'ip_address' => '127.0.0.1',
        ]);

        $content = 'Admin casino note https://a.example https://b.example https://c.example';

        $this->actingAs($user)
            ->postJson(route('fob-comment.comments.reply', $parent->getKey()), ['content' => $content])
            ->assertOk();

        $this->assertTrue(Comment::query()->where('reply_to', $parent->getKey())->where('content', $content)->exists());
    }

    protected function createAdmin(): User
    {
        $user = new User();
        $user->forceFill([
            'first_name' => 'Test',
            'last_name' => 'Admin',
            'email' => 'comment-spam-' . uniqid() . '@example.com',
            'password' => 'password',
            'super_user' => 1,
        ]);
        $user->save();

        // The admin guard only lets activated users in.
        app(ActivateUserService::class)->activate($user);

        return $user;
    }

    protected function postComment(array $attributes)
    {
        return $this->postJson(route('fob-comment.public.comments.store'), [
            'name' => 'Tester',
            'email' => 'tester@example.com',
            'content' => 'A spam filter test comment',
            'reference_url' => url('fob-comment-spam-test'),
            ...$attributes,
        ]);
    }
}
