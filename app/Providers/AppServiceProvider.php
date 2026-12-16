<?php

namespace App\Providers;

use App\Repositories\CollectionTest\CollectionTestInterface;
use App\Repositories\CollectionTest\CollectionTestRepository;
use App\Repositories\CustomerOrder\CustomerOrderInterface;
use App\Repositories\CustomerOrder\CustomerOrderRepository;
use App\Repositories\Flashcard\FlashcardInterface;
use App\Repositories\Flashcard\FlashcardRepository;
use App\Repositories\FlashcardCollection\FlashcardCollectionInterface;
use App\Repositories\FlashcardCollection\FlashcardCollectionRepository;
use App\Repositories\Order\OrderInterface;
use App\Repositories\Order\OrderRepository;
use App\Repositories\Question\QuestionInterface;
use App\Repositories\Question\QuestionRepository;
use App\Repositories\RefreshToken\RefreshTokenInterface;
use App\Repositories\RefreshToken\RefreshTokenRepository;
use App\Repositories\TestType\TestTypeInterface;
use App\Repositories\TestType\TestTypeRepository;
use App\Repositories\User\UserInterface;
use App\Repositories\User\UserRepository;
use App\Repositories\UserTestAnswer\UserTestAnswerInterface;
use App\Repositories\UserTestAnswer\UserTestAnswerRepository;
use App\Repositories\UserTestAttempt\UserTestAttemptInterface;
use App\Repositories\UserTestAttempt\UserTestAttemptRepository;
use App\Services\CustomerOrderService\CustomerOrderService;
use App\Services\Order\OrderService;
use App\Services\SpeakingAssessment\FixturePronunciationScorer;
use App\Services\SpeakingAssessment\OpenPronounceClient;
use App\Services\SpeakingAssessment\OpenSpeakingLevelEvaluatorClient;
use App\Services\SpeakingAssessment\PronunciationScorer;
use App\Services\SpeakingAssessment\SpeakingLevelEvaluator;
use App\Services\SpeakingAssessment\SpeechaceClient;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(UserInterface::class, UserRepository::class);
        $this->app->bind(RefreshTokenInterface::class, RefreshTokenRepository::class);
        $this->app->bind(OrderInterface::class, OrderRepository::class);
        $this->app->bind(CustomerOrderInterface::class, CustomerOrderRepository::class);
        $this->app->bind(FlashcardInterface::class, FlashcardRepository::class);
        $this->app->bind(FlashcardCollectionInterface::class, FlashcardCollectionRepository::class);
        $this->app->bind(CollectionTestInterface::class, CollectionTestRepository::class);
        $this->app->bind(TestTypeInterface::class, TestTypeRepository::class);
        $this->app->bind(QuestionInterface::class, QuestionRepository::class);
        $this->app->bind(UserTestAttemptInterface::class, UserTestAttemptRepository::class);
        $this->app->bind(UserTestAnswerInterface::class, UserTestAnswerRepository::class);

        $this->app->bind(PronunciationScorer::class, function ($app) {
            return match (config('services.speaking_assessment.provider')) {
                'openpronounce' => $app->make(OpenPronounceClient::class),
                'fixture' => $app->make(FixturePronunciationScorer::class),
                default => $app->make(SpeechaceClient::class),
            };
        });

        $this->app->bind(SpeakingLevelEvaluator::class, OpenSpeakingLevelEvaluatorClient::class);

        // Service bindings
        $this->app->bind(CustomerOrderService::class, function ($app) {
            return new CustomerOrderService($app->make(CustomerOrderInterface::class));
        });

        $this->app->bind(OrderService::class, function ($app) {
            return new OrderService(
                $app->make(OrderInterface::class),
                $app->make(CustomerOrderService::class)
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Ở production mọi URL sinh ra (avatar, link audio...) phải là https,
        // vì bản Android release chặn cleartext HTTP.
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }
    }
}
