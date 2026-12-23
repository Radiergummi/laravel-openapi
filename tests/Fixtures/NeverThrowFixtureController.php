<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Radiergummi\OpenApi\Attributes\Response;
use Radiergummi\OpenApi\Tests\Fixtures\Models\Article;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\Concerns\RefusesFixtureRequests;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\FixedStatusFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\GoneFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\InheritedVariableStatusFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\InterfaceFixedFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\InterfaceStatusFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\MissingFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\ShortNameFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\StatusArgumentFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\TeapotFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\ValidationFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\VariableStatusFixtureException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException as Missing;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

use function __;
use function abort;
use function report;
use function response;

/**
 * One action per shape of a `never` action that throws. The unreachable statements and the odd
 * spellings are the point: each is a body the lone-throw reader must match or refuse.
 */
class NeverThrowFixtureController extends Controller
{
    use RefusesFixtureRequests;

    /** @var class-string<Throwable> */
    private string $exceptionClass = NotFoundHttpException::class;

    /** @var list<mixed> */
    private array $arguments = [];

    public function __construct(
        private readonly Validator $validator,
        private readonly ?Throwable $exception = null,
        private readonly bool $flag = false,
    ) {}

    // region Matched

    public function mapped(): never
    {
        throw new NotFoundHttpException('gone');
    }

    public function parenthesised(): never
    {
        throw (new ConflictHttpException());
    }

    public function attributed(): never
    {
        throw new GoneFixtureException();
    }

    public function fixedStatus(): never
    {
        throw new FixedStatusFixtureException();
    }

    public function fixedStatusWithMessage(): never
    {
        throw new FixedStatusFixtureException(__('messages.payment'));
    }

    public function frameworkWithCode(): never
    {
        throw new NotFoundHttpException('gone', null, 503, ['X-Reason' => 'gone']);
    }

    public function laravelWithUntypedArguments(): never
    {
        throw new ThrottleRequestsException('slow down', null, [], 503);
    }

    public function variableStatusDefault(): never
    {
        throw new VariableStatusFixtureException();
    }

    public function variableStatusMessageOnly(): never
    {
        throw new VariableStatusFixtureException(__('messages.bad'));
    }

    public function variableStatusNamedMessage(): never
    {
        throw new VariableStatusFixtureException(message: 'bad');
    }

    public function interfaceBuiltByPhp(): never
    {
        throw new InterfaceFixedFixtureException('conflict', 503);
    }

    public function aliased(): never
    {
        throw new Missing();
    }

    public function namespaceRelative(): never
    {
        throw new namespace\NeverThrow\GoneFixtureException();
    }

    public function trailingComment(): never
    {
        throw new NotFoundHttpException(); // nothing below is reachable
    }

    public function trailingCommentLine(): never
    {
        throw new NotFoundHttpException();
        // nothing below is reachable
    }

    public function leadingComment(): never
    {
        // The resource was removed.
        throw new NotFoundHttpException();
    }

    public function validationWithValidator(): never
    {
        throw new ValidationException($this->validator);
    }

    /**
     * @throws ConflictHttpException
     */
    public function declaredOther(): never
    {
        throw new NotFoundHttpException();
    }

    /**
     * @throws NotFoundHttpException
     */
    public function declaredSameStatus(): never
    {
        throw new MissingFixtureException();
    }

    public function missing(): never
    {
        throw new MissingFixtureException();
    }

    public function afterFormRequest(SimpleFormRequest $request): never
    {
        throw new UnprocessableEntityHttpException();
    }

    public function afterBinding(Article $article): never
    {
        throw new NotFoundHttpException();
    }

    public function ordinaryForm(SimpleFormRequest $request): JsonResponse
    {
        return new JsonResponse();
    }

    public function ordinaryBinding(Article $article): JsonResponse
    {
        return new JsonResponse();
    }

    /**
     * @throws NotFoundHttpException
     */
    public function declaredToo(): never
    {
        throw new NotFoundHttpException();
    }

    /**
     * @throws ShortNameFixtureException
     */
    public function declaredShortName(): never
    {
        throw new ShortNameFixtureException();
    }

    #[Response(status: 404, description: 'Authored not found.')]
    public function explicitResponse(): never
    {
        throw new NotFoundHttpException();
    }

    /**
     * A known limit: the argument never returns, so the documented 404 is in fact a 403.
     */
    public function neverReturningArgument(): never
    {
        throw new NotFoundHttpException(abort(403));
    }

    // endregion

    // region Refused with a note

    public function variable(): never
    {
        throw $this->exception;
    }

    public function factory(): never
    {
        throw $this->notFound();
    }

    public function staticFactory(): never
    {
        throw ValidationException::withMessages(['name' => 'Required.']);
    }

    public function fluent(): never
    {
        throw (new AuthorizationException())->withStatus(404);
    }

    public function coalesce(): never
    {
        throw $this->exception ?? new NotFoundHttpException();
    }

    public function ternary(): never
    {
        throw $this->flag ? new NotFoundHttpException() : new ConflictHttpException();
    }

    public function dynamicClass(): never
    {
        throw new $this->exceptionClass();
    }

    public function anonymous(): never
    {
        throw new class () extends NotFoundHttpException {};
    }

    public function newSelf(): never
    {
        throw new self($this->validator);
    }

    public function newStatic(): never
    {
        throw new static($this->validator);
    }

    public function newParent(): never
    {
        throw new parent();
    }

    public function notThrowable(): never
    {
        throw new JsonResponse();
    }

    public function unmappedSubclass(): never
    {
        throw new TeapotFixtureException();
    }

    public function shortNameConfigured(): never
    {
        throw new ShortNameFixtureException();
    }

    public function bareHttpException(): never
    {
        throw new HttpException(503);
    }

    public function statusArgument(): never
    {
        throw new StatusArgumentFixtureException(503, 'x');
    }

    public function variableStatus(): never
    {
        throw new VariableStatusFixtureException('unavailable', 503);
    }

    public function variableStatusNamed(): never
    {
        throw new VariableStatusFixtureException(status: 503);
    }

    public function variableStatusUnpacked(): never
    {
        throw new VariableStatusFixtureException(...$this->arguments);
    }

    public function variableStatusInherited(): never
    {
        throw new InheritedVariableStatusFixtureException('unavailable', 503);
    }

    public function interfaceStatus(): never
    {
        throw new InterfaceStatusFixtureException(503);
    }

    public function interfaceStatusUntyped(): never
    {
        throw new InterfaceStatusFixtureException(fallback: 503);
    }

    public function validationWithResponse(): never
    {
        throw new ValidationException($this->validator, response()->json(['message' => 'x'], 400));
    }

    public function validationSubclassWithResponse(): never
    {
        throw new ValidationFixtureException($this->validator, response()->noContent(400));
    }

    public function validationNamedArgument(): never
    {
        throw new ValidationException(validator: $this->validator);
    }

    public function validationUnpacked(): never
    {
        throw new ValidationException(...$this->arguments);
    }

    // endregion

    // region Not a lone throw: nothing attempted, nothing logged

    public function thenStatement(): never
    {
        throw new NotFoundHttpException();
        $unreachable = 1;
    }

    public function precededByCall(): never
    {
        $this->touch();

        throw new NotFoundHttpException();
    }

    public function commentThrowStatement(): never
    {
        // The resource was removed.
        throw new NotFoundHttpException();
        $unreachable = 1;
    }

    public function throwCommentStatement(): never
    {
        throw new NotFoundHttpException(); // unreachable below
        $unreachable = 1;
    }

    public function throwEmptyStatementStatement(): never
    {
        throw new NotFoundHttpException();
        /* a commented empty statement leaves a no-op node between the two */ ;
        $unreachable = 1;
    }

    /**
     * Ten no-op nodes between the throw and the statement that ends the claim to a lone throw:
     * only a count over the whole body sees it.
     */
    public function throwManyEmptyStatementsStatement(): never
    {
        throw new NotFoundHttpException();
        /* 1 */ ;
        /* 2 */ ;
        /* 3 */ ;
        /* 4 */ ;
        /* 5 */ ;
        /* 6 */ ;
        /* 7 */ ;
        /* 8 */ ;
        /* 9 */ ;
        /* 10 */ ;
        $unreachable = 1;
    }

    public function emptyStatementThrowStatement(): never
    {
        /* a commented empty statement leaves a no-op node before the two */ ;

        throw new NotFoundHttpException();
        $unreachable = 1;
    }

    public function statementCommentThrow(): never
    {
        $this->touch();

        // Then give up.
        throw new NotFoundHttpException();
    }

    public function conditional(): never
    {
        if ($this->flag) {
            throw new NotFoundHttpException();
        }

        throw new ConflictHttpException();
    }

    public function insideTry(): never
    {
        try {
            throw new NotFoundHttpException();
        } finally {
            report('x');
        }
    }

    public function block(): never
    {
        {
            throw new NotFoundHttpException();
        }
    }

    public function declareThenThrow(): never
    {
        declare(ticks=1);

        throw new NotFoundHttpException();
    }

    public function abortOnly(): never
    {
        abort(404);
    }

    public function notNever(): JsonResponse
    {
        throw new NotFoundHttpException();
    }

    /**
     * @return never
     */
    public function docblockNever()
    {
        throw new NotFoundHttpException();
    }

    // endregion

    private function notFound(): NotFoundHttpException
    {
        return new NotFoundHttpException();
    }

    private function touch(): void {}
}
