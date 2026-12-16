<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ready-made sets of sign-up questions (food for a BBQ, bringing a guest),
 * so an organiser doesn't type the same ones for every activity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('question_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // Same shape as agenda_items.registration_questions.
            $table->json('questions');
            $table->timestamps();
        });

        $now = now();
        $templates = [
            'Eten (BBQ, diner)' => [
                ['id' => 'diet', 'label' => 'Wat eet je?', 'type' => 'choice', 'options' => ['Vlees', 'Vegetarisch', 'Veganistisch'], 'required' => true, 'show_at_check_in' => true],
                ['id' => 'allergies', 'label' => 'Allergieën of andere dieetwensen', 'type' => 'short', 'options' => [], 'required' => false, 'show_at_check_in' => true],
            ],
            'Iemand meenemen' => [
                ['id' => 'guest', 'label' => 'Ik neem iemand mee', 'type' => 'boolean', 'options' => [], 'required' => false, 'show_at_check_in' => true],
                ['id' => 'guest_name', 'label' => 'Naam van je gast', 'type' => 'short', 'options' => [], 'required' => false, 'show_at_check_in' => true],
            ],
            'Helpen' => [
                ['id' => 'help', 'label' => 'Ik help mee met opbouwen of opruimen', 'type' => 'boolean', 'options' => [], 'required' => false, 'show_at_check_in' => false],
            ],
        ];

        foreach ($templates as $name => $questions) {
            DB::table('question_templates')->insert([
                'name' => $name,
                'questions' => json_encode($questions),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('question_templates');
    }
};
