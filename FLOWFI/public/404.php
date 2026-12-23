<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Install/Installer.php';
flowfi_require_installed();
flowfi_public_headers();
require_once __DIR__ . '/_public.php';

http_response_code(404);
flowfi_public_page_start('Page not found', 'The page you were looking for could not be found.');
?>
<article class="prose">
    <span class="section-kicker">404</span>
    <h1>That page does not exist.</h1>
    <p class="prose-lead">The link may be out of date, or the page may have moved.</p>
    <p><a class="button button-dark" href="/">Go to the guest portal <span aria-hidden="true">→</span></a></p>
</article>
<?php flowfi_public_page_end(); ?>
