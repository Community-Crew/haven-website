<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A ready-made set of sign-up questions, loaded into an activity in the
 * admin. The activity gets its own copy: editing a template later doesn't
 * change activities that used it.
 */
class QuestionTemplate extends Model
{
    use Auditable;

    protected $fillable = ['name', 'questions'];

    protected $casts = ['questions' => 'array'];

    /**
     * The questions with fresh ids, so loading the same template twice (or
     * next to another) never makes two questions share where their answers
     * are stored.
     *
     * @return list<array<string, mixed>>
     */
    public function copyOfQuestions(): array
    {
        return collect($this->questions ?? [])
            // Templates from before the check-in switch: on, like a new question.
            ->map(fn (array $question) => ['show_at_check_in' => true, ...$question, 'id' => Str::lower(Str::random(8))])
            ->values()
            ->all();
    }
}
