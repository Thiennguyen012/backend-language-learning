<?php

namespace Database\Seeders;

use App\Models\SpeakingAssessment\PronunciationSentence;
use Illuminate\Database\Seeder;

class PronunciationSentenceSeeder extends Seeder
{
    public function run(): void
    {
        $sentences = [
            ['I usually take a short walk after dinner.', 'A2', 'daily-life'],
            ['My brother plays football with his friends every weekend.', 'A2', 'daily-life'],
            ['Could you tell me where the nearest bus stop is?', 'A2', 'travel'],
            ['We are planning a small picnic for Sunday afternoon.', 'A2', 'daily-life'],
            ['She always drinks a glass of water in the morning.', 'A2', 'health'],
            ['I need to buy some vegetables on my way home.', 'A2', 'shopping'],
            ['The weather is warm enough to eat outside today.', 'A2', 'weather'],
            ['My favorite cafe serves fresh bread and hot coffee.', 'A2', 'food'],
            ['Please remember to turn off the lights before you leave.', 'A2', 'home'],
            ['I often listen to music while I am cooking dinner.', 'A2', 'daily-life'],
            ['They moved to a new apartment near the city center.', 'A2', 'home'],
            ['Would you like to watch a movie with us tonight?', 'A2', 'entertainment'],
            ['The train was late, so we arrived after lunch.', 'A2', 'travel'],
            ['I am saving money because I want to travel next summer.', 'A2', 'travel'],
            ['Our teacher gave us some useful advice for the exam.', 'A2', 'education'],
            ['This restaurant is cheaper than the one across the street.', 'A2', 'food'],
            ['I have lived in this neighborhood for three years.', 'A2', 'home'],
            ['If I have enough time, I will visit the museum.', 'B1', 'travel'],
            ['We should leave early to avoid the heavy traffic.', 'B1', 'travel'],
            ['She was reading a book when her friend called.', 'B1', 'daily-life'],
            ['The hotel room was clean, comfortable, and surprisingly quiet.', 'B1', 'travel'],
            ['I enjoy learning English because it helps me meet new people.', 'B1', 'education'],
            ['Although it was raining, we still enjoyed our day trip.', 'B1', 'travel'],
            ['The book I borrowed was more interesting than I expected.', 'B1', 'education'],
            ['He decided to take the stairs instead of the elevator.', 'B1', 'health'],
            ['Working from home can save both time and money.', 'B1', 'work'],
            ['I forgot my umbrella, but luckily the rain stopped soon.', 'B1', 'weather'],
            ['There are several ways to improve your speaking skills.', 'B1', 'education'],
            ['My parents taught me how to cook this simple meal.', 'B1', 'food'],
            ['We had to change our plans because the shop was closed.', 'B1', 'shopping'],
            ['I would like to learn more about different cultures.', 'B1', 'culture'],
            ['The park is a peaceful place to relax after work.', 'B1', 'daily-life'],
            ['Before going to bed, I prepare everything for the next day.', 'B1', 'daily-life'],
            ['Public transport is convenient when the roads are busy.', 'B1', 'travel'],
            ['She speaks slowly so that everyone can understand her.', 'B1', 'communication'],
            ['I think regular exercise is important for a healthy life.', 'B1', 'health'],
        ];

        foreach ($sentences as [$text, $level, $topic]) {
            PronunciationSentence::query()->updateOrCreate(
                ['text' => $text, 'dialect' => 'en-us'],
                [
                    'level' => $level,
                    'topic' => $topic,
                    'is_active' => true,
                ]
            );
        }
    }
}
