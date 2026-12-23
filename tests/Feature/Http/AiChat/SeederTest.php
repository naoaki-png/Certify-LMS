<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\User;
use Database\Seeders\AiChatSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_section_general_and_failed_conversations(): void
    {
        $student = User::factory()->student()->inProgress()->create(['email' => 'student@certify-lms.test']);
        $certification = Certification::factory()->published()->create();
        Enrollment::factory()->learning()->create(['user_id' => $student->id, 'certification_id' => $certification->id]);
        $chapter = Chapter::factory()->forPart(Part::factory()->forCertification($certification)->published()->create())->published()->create();
        Section::factory()->forChapter($chapter)->published()->create();

        $this->seed(AiChatSeeder::class);

        $conversations = AiChatConversation::query()->where('user_id', $student->id)->get();
        $this->assertCount(1, $conversations->whereNotNull('section_id'));
        $this->assertCount(3, $conversations->whereNull('section_id'));
        $this->assertSame(1, AiChatMessage::query()->where('status', 'error')->count());
    }
}
