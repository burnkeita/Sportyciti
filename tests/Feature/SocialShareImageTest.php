<?php

namespace Tests\Feature;

use App\Jobs\OptimiseImage;
use App\Models\Article;
use App\Models\Category;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SocialShareImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSite();
    }

    private function articleWithUploadedImage(): Article
    {
        Storage::disk('public')->putFileAs('media/2027/01', UploadedFile::fake()->image('stadium.jpg', 3000, 2000), 'stadium.jpg');

        $media = Media::create([
            'title' => 'Stadium',
            'disk' => 'public',
            'path' => 'media/2027/01/stadium.jpg',
            'alt_text' => 'A packed stadium',
            'rights_confirmed' => true,
        ]);

        return Article::factory()->published()->create([
            'category_id' => Category::whereNull('parent_id')->value('id'),
            'featured_media_id' => $media->id,
        ]);
    }

    public function test_shared_story_uses_a_1200x630_jpeg_even_when_the_queue_never_processed_the_upload(): void
    {
        Storage::fake('public');
        Queue::fake([OptimiseImage::class]);
        $article = $this->articleWithUploadedImage();

        $response = $this->get($article->url())->assertOk();

        $sharePath = 'media/2027/01/variants/stadium-og.jpg';
        $shareUrl = Storage::disk('public')->url($sharePath);
        $response->assertSee('<meta property="og:image" content="'.$shareUrl.'">', false)
            ->assertSee('<meta name="twitter:image" content="'.$shareUrl.'">', false)
            ->assertSee('<meta property="og:image:type" content="image/jpeg">', false)
            ->assertSee('<meta property="og:image:width" content="1200">', false)
            ->assertSee('<meta property="og:image:height" content="630">', false)
            ->assertSee('<meta property="og:image:alt" content="A packed stadium">', false);

        Storage::disk('public')->assertExists($sharePath);
        [$width, $height, $type] = getimagesizefromstring(Storage::disk('public')->get($sharePath));
        $this->assertSame([1200, 630, IMAGETYPE_JPEG], [$width, $height, $type]);
        $this->assertLessThan(300 * 1024, Storage::disk('public')->size($sharePath), 'Share images must stay under WhatsApp\'s preview size limit.');
    }

    public function test_story_without_an_image_shares_the_default_site_image(): void
    {
        $article = Article::factory()->published()->create(['category_id' => Category::whereNull('parent_id')->value('id')]);

        $this->get($article->url())
            ->assertOk()
            ->assertSee('<meta property="og:image" content="'.asset('images/og-default.png').'">', false)
            ->assertSee('<meta property="og:image:type" content="image/png">', false)
            ->assertSee('<meta property="og:image:width" content="1200">', false);
    }

    public function test_media_optimise_command_backfills_missing_share_images(): void
    {
        Storage::fake('public');
        Queue::fake([OptimiseImage::class]);
        $media = $this->articleWithUploadedImage()->featuredMedia;

        $this->artisan('media:optimise')->assertSuccessful();

        $variants = $media->fresh()->variants;
        $this->assertSame('media/2027/01/variants/stadium-og.jpg', $variants['og']);
        $this->assertArrayHasKey('lg', $variants);
        Storage::disk('public')->assertExists($variants['og']);
    }
}
