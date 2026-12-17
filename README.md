## Starting the server

symfony server:start

## Error pages

Unhandled Symfony exceptions use `App\Controller\ErrorController::show`, configured
in `config/packages/framework.yaml`. Edit `templates/error/error.html.php` to change
the responsive HTML layout. Error details expand without JavaScript.

With `APP_DEBUG=1`, the disclosure shows the escaped exception message. With
`APP_DEBUG=0`, only a safe public explanation is shown. HTTP status codes and
exception headers are preserved. Requests preferring JSON receive an
`application/problem+json` response with `status`, `title`, and `detail` fields.
Responses explicitly returned by existing controllers are not changed.

Run `php tests/error-pages.php` to check rendering, escaping, production message
redaction, JSON negotiation, and the Symfony error-controller integration.
