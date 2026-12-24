<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // Réponses JSON (app mobile, back-office) : toujours un message français clair,
        // au même format que les contrôleurs : {statut, message, erreurs}.
        $this->renderable(function (Throwable $e, $request) {
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return null;
            }

            if ($e instanceof ValidationException) {
                $erreurs = $e->errors();
                $premier = collect($erreurs)->flatten()->first();
                return response()->json([
                    'statut' => false,
                    'message' => $premier ?: 'Certaines informations sont incorrectes. Vérifiez le formulaire.',
                    'erreurs' => $erreurs,
                    'errors' => $erreurs,
                ], $e->status);
            }

            [$code, $message] = match (true) {
                $e instanceof AuthenticationException => [401, 'Votre session a expiré. Reconnectez-vous.'],
                $e instanceof AuthorizationException => [403, 'Vous n\'avez pas accès à cette action.'],
                $e instanceof ThrottleRequestsException => [429, 'Trop d\'essais d\'affilée. Patientez une minute, puis réessayez.'],
                $e instanceof ModelNotFoundException,
                $e instanceof NotFoundHttpException => [404, 'Élément introuvable : il a peut-être été supprimé. Actualisez la page.'],
                $e instanceof MethodNotAllowedHttpException => [405, 'Cette action n\'est pas disponible. Mettez l\'application à jour.'],
                $e instanceof PostTooLargeException => [413, 'Le fichier est trop lourd. Choisissez un fichier plus petit (5 Mo maximum).'],
                $e instanceof HttpExceptionInterface => [$e->getStatusCode(), $this->messageHttp($e)],
                default => [500, 'Le serveur a rencontré un problème. Réessayez dans un instant ; si cela continue, contactez FANDRIO.'],
            };

            $reponse = response()->json(['statut' => false, 'message' => $message, 'erreurs' => []], $code);
            if ($e instanceof HttpExceptionInterface) {
                $reponse->withHeaders($e->getHeaders());
            }
            return $reponse;
        });
    }

    /** Message d'un abort() : gardé s'il a été écrit pour l'utilisateur, sinon texte générique. */
    private function messageHttp(HttpExceptionInterface $e): string
    {
        $m = trim((string) $e->getMessage());
        if ($m !== '' && ! preg_match('/^[A-Za-z ]+\.?$/', $m)) {
            return $m; // message métier en français (abort(403, 'Cette action est réservée…'))
        }
        return match ($e->getStatusCode()) {
            401 => 'Votre session a expiré. Reconnectez-vous.',
            403 => 'Vous n\'avez pas accès à cette action.',
            419 => 'Votre session a expiré. Reconnectez-vous.',
            503 => 'FANDRIO est en maintenance. Réessayez dans quelques minutes.',
            default => 'L\'action n\'a pas abouti. Réessayez dans un instant.',
        };
    }
}
