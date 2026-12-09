<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Part;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Part;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ContentTestHelpers;
use Tests\TestCase;

/**
 * 画面のドラッグ操作(JS からの PATCH)による Part / Chapter / Section の並び替え。
 */
class ReorderFromScreenTest extends TestCase
{
    use ContentTestHelpers, RefreshDatabase;

    /**
     * @return array<string, array{0: string}>
     */
    public static function levels(): array
    {
        return [
            'Part' => ['part'],
            'Chapter' => ['chapter'],
            'Section' => ['section'],
        ];
    }

    /**
     * 並び替え対象が 2 件ある状態を作る。
     *
     * @return array{cert: Certification, screen: string, endpoint: string, a: Part|Chapter|Section, b: Part|Chapter|Section}
     */
    private function makeList(string $level): array
    {
        $cert = Certification::factory()->published()->create();
        [$part, $chapter, $section] = $this->makePartChain($cert, 'draft');

        [$a, $screen, $endpoint] = match ($level) {
            'part' => [$part, route('admin.certifications.parts.index', $cert), route('admin.certifications.parts.reorder', $cert)],
            'chapter' => [$chapter, route('admin.parts.show', $part), route('admin.parts.chapters.reorder', $part)],
            'section' => [$section, route('admin.chapters.show', $chapter), route('admin.chapters.sections.reorder', $chapter)],
        };
        $b = match ($level) {
            'part' => Part::factory()->forCertification($cert)->create(['order' => 2]),
            'chapter' => Chapter::factory()->forPart($part)->create(['order' => 2]),
            'section' => Section::factory()->forChapter($chapter)->create(['order' => 2]),
        };
        $a->update(['order' => 1]);

        return compact('cert', 'screen', 'endpoint', 'a', 'b');
    }

    #[DataProvider('levels')]
    public function test_screen_loads_the_reorder_script(string $level): void
    {
        $list = $this->makeList($level);

        $html = $this->actingAs(User::factory()->admin()->create())
            ->get($list['screen'])
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('#<script[^>]+src="[^"]*reorder[^"]*\.js"#', $html);
    }

    #[DataProvider('levels')]
    public function test_json_request_saves_the_order_and_returns_json_without_redirect(string $level): void
    {
        $list = $this->makeList($level);

        $this->actingAs(User::factory()->admin()->create())
            ->patchJson($list['endpoint'], ['ids' => [$list['b']->id, $list['a']->id]])
            ->assertOk()
            ->assertExactJson(['message' => '並び順を更新しました。'])
            ->assertSessionMissing('success');

        $this->assertSame(1, $list['b']->fresh()->order);
        $this->assertSame(2, $list['a']->fresh()->order);
    }

    #[DataProvider('levels')]
    public function test_non_json_request_still_redirects_to_the_screen(string $level): void
    {
        $list = $this->makeList($level);

        $this->actingAs(User::factory()->admin()->create())
            ->patch($list['endpoint'], ['ids' => [$list['b']->id, $list['a']->id]])
            ->assertRedirect($list['screen'])
            ->assertSessionHas('success');
    }

    #[DataProvider('levels')]
    public function test_assigned_coach_can_reorder_from_screen(string $level): void
    {
        $list = $this->makeList($level);
        $coach = User::factory()->coach()->create();
        $this->assignCoach($coach, $list['cert']);

        $this->actingAs($coach)
            ->patchJson($list['endpoint'], ['ids' => [$list['b']->id, $list['a']->id]])
            ->assertOk();

        $this->assertSame(1, $list['b']->fresh()->order);
    }

    #[DataProvider('levels')]
    public function test_others_cannot_reorder(string $level): void
    {
        $list = $this->makeList($level);
        $payload = ['ids' => [$list['b']->id, $list['a']->id]];

        foreach ([User::factory()->coach()->create(), User::factory()->student()->create()] as $user) {
            $this->actingAs($user)->patchJson($list['endpoint'], $payload)->assertForbidden();
        }

        $this->assertSame(1, $list['a']->fresh()->order);
        $this->assertSame(2, $list['b']->fresh()->order);
    }

    #[DataProvider('levels')]
    public function test_incomplete_id_list_is_rejected(string $level): void
    {
        $list = $this->makeList($level);

        $this->actingAs(User::factory()->admin()->create())
            ->patchJson($list['endpoint'], ['ids' => [$list['b']->id]])
            ->assertStatus(422);

        $this->assertSame(1, $list['a']->fresh()->order);
    }
}
