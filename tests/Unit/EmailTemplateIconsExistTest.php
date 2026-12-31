<?php

namespace FriendsOfBotble\Comment\Tests\Unit;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** The email gets an empty image address when the core has no picture for the icon that a template names. */
class EmailTemplateIconsExistTest extends TestCase
{
    public function test_every_icon_of_the_email_templates_exists(): void
    {
        $templates = File::glob(plugin_path('fob-comment/resources/email-templates/*.tpl'));
        $this->assertNotEmpty($templates);

        $missing = [];

        foreach ($templates as $template) {
            preg_match_all("/'([\w-]+)'\s*\|\s*icon_url/", File::get($template), $matches);

            foreach ($matches[1] as $icon) {
                if (! File::exists(core_path("base/public/images/email-icons/$icon.png"))) {
                    $missing[] = basename($template) . ': ' . $icon;
                }
            }
        }

        $this->assertSame([], $missing);
    }
}
