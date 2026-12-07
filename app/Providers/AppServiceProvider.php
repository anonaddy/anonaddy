<?php

namespace App\Providers;

use App\Http\Controllers\Auth\WebauthnAuthenticateController;
use App\Http\Responses\LoginViewResponse;
use App\Http\Responses\RegisterSuccessResponse;
use App\Http\Responses\RegisterViewResponse;
use App\Models\PersonalAccessToken;
use App\Webauthn\EnabledCredentialAssertionValidator;
use Cose\Algorithm\ManagerFactory as CoseAlgorithmManagerFactory;
use Cose\Algorithm\Signature\ECDSA;
use Cose\Algorithm\Signature\EdDSA;
use Cose\Algorithm\Signature\RSA;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use LaravelWebauthn\Http\Controllers\AuthenticateController;
use LaravelWebauthn\Services\Webauthn;
use LaravelWebauthn\Services\Webauthn\CredentialAssertionValidator;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Webauthn::registerViewResponseUsing(RegisterViewResponse::class);
        Webauthn::registerSuccessResponseUsing(RegisterSuccessResponse::class);
        Webauthn::loginViewResponseUsing(LoginViewResponse::class);

        $this->app->bind(AuthenticateController::class, WebauthnAuthenticateController::class);
        $this->app->bind(CredentialAssertionValidator::class, EnabledCredentialAssertionValidator::class);

        $this->bindCoseAlgorithmManagerFactory();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventAccessingMissingAttributes();
        Model::preventSilentlyDiscardingAttributes();
        Model::preventLazyLoading();

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        Password::defaults(function () {
            $rule = Password::min(8);

            return $this->app->isProduction()
                        ? $rule->letters()->uncompromised()
                        : $rule;
        });

        Builder::macro('jsonPaginate', function (?int $maxResults = null, ?int $defaultSize = null) {
            $maxResults = $maxResults ?? 100;
            $defaultSize = $defaultSize ?? 100;
            $paginationMethod = 'paginate'; // 'simplePaginate' or 'paginate';

            // (int) makes null values 0 which causes errors!
            $size = (int) is_null(request()->input('page.size')) ? $defaultSize : request()->input('page.size');

            $size = $size > $maxResults ? $maxResults : $size;

            $paginator = $this
                ->{$paginationMethod}($size, ['*'], 'page.number')
                ->setPageName('page[number]')
                ->appends(Arr::except(request()->input(), 'page.number'));

            return $paginator;
        });

        Collection::macro('jsonPaginate', function (?int $maxResults = null, ?int $defaultSize = null, $page = null) {
            $maxResults = $maxResults ?? 100;
            $defaultSize = $defaultSize ?? 100;
            $size = (int) is_null(request()->input('page.size')) ? $defaultSize : request()->input('page.size');

            $size = $size > $maxResults ? $maxResults : $size;
            $page = (int) is_null(request()->input('page.number')) ? 1 : request()->input('page.number');

            return new LengthAwarePaginator(
                $this->forPage($page, $size),
                $this->count(),
                $size,
                $page,
                [
                    'path' => LengthAwarePaginator::resolveCurrentPath(),
                    'query' => Arr::except(LengthAwarePaginator::resolveQueryString(), 'page.number'),
                    'pageName' => 'page[number]',
                ]
            );
        });

        Collection::macro('paginate', function (?int $defaultSize = null, ?int $maxResults = null, $page = null) {
            $maxResults = $maxResults ?? 100;
            $defaultSize = $defaultSize ?? 25;
            $size = (int) is_null(request()->input('pageSize')) ? $defaultSize : request()->input('pageSize');

            $size = $size > $maxResults ? $maxResults : $size;
            $page = (int) is_null(request()->input('page')) ? 1 : request()->input('page');

            return new LengthAwarePaginator(
                $this->forPage($page, $size)->values(),
                $this->count(),
                $size,
                $page,
                [
                    'path' => LengthAwarePaginator::resolveCurrentPath(),
                    'query' => Arr::except(LengthAwarePaginator::resolveQueryString(), 'page'),
                    'pageName' => 'page',
                ]
            );
        });
    }

    /**
     * laravel-webauthn constructs RS1 without acknowledging that SHA-1 is insecure.
     * cose-lib 4.7+ emits E_USER_WARNING, which Laravel converts to an exception.
     * Ed256 and Ed512 also warn unless the caller acknowledges that they are non-standard.
     */
    private function bindCoseAlgorithmManagerFactory(): void
    {
        $this->app->bind(
            CoseAlgorithmManagerFactory::class,
            fn () => tap(new CoseAlgorithmManagerFactory, function (CoseAlgorithmManagerFactory $factory): void {
                $algorithms = [
                    RSA\RS256::class,
                    RSA\RS384::class,
                    RSA\RS512::class,
                    RSA\PS256::class,
                    RSA\PS384::class,
                    RSA\PS512::class,
                    ECDSA\ES256::class,
                    ECDSA\ES256K::class,
                    ECDSA\ES384::class,
                    ECDSA\ES512::class,
                    // Ed25519 uses the same identifier as EdDSA. Registering both warns.
                    EdDSA\EdDSA::class,
                ];

                $factory->add((string) RSA\RS1::identifier(), RSA\RS1::create(acknowledgeInsecureAlgorithm: true));
                $factory->add((string) EdDSA\Ed256::identifier(), EdDSA\Ed256::create(acknowledgeNonStandardAlgorithm: true));
                $factory->add((string) EdDSA\Ed512::identifier(), EdDSA\Ed512::create(acknowledgeNonStandardAlgorithm: true));

                foreach ($algorithms as $algorithm) {
                    $factory->add((string) $algorithm::identifier(), new $algorithm);
                }
            })
        );
    }
}
