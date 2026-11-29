<?php
/*
 * @package     plg_captcha_captchala
 * @copyright   (C) 2026 CaptchaLa
 * @license     GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Captchala\Plugin\Captcha\Captchala\Extension;

defined('_JEXEC') || die;

use Captchala\Client;
use Captchala\Cms\Action;
use Captchala\Cms\Widget;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\CaptchaField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;
use RuntimeException;
use SimpleXMLElement;
use Throwable;

/**
 * CaptchaLa CAPTCHA plugin for Joomla 4 / 5.
 *
 * Implements the standard Joomla captcha plugin contract (`onInit`,
 * `onDisplay`, `onCheckAnswer`) and emits the canonical CaptchaLa widget
 * markup produced by `Captchala\Cms\Widget::renderHtml()`. Server-side
 * validation is performed by `Captchala\Client::validate()`.
 *
 * @since 1.0.0
 */
final class Captchala extends CMSPlugin implements SubscriberInterface
{
    /**
     * Server-token lifetime in seconds (API maximum).
     */
    private const TOKEN_TTL = 900;

    /**
     * Per-request server token cache, keyed by resolved action.
     *
     * @var array<string, string>
     */
    private array $serverTokenCache = [];

    /**
     * Tracks whether the loader script has already been injected on this
     * page render. Joomla may call `onInit` more than once when several
     * forms share a layout.
     */
    private bool $assetsInitialised = false;

    /**
     * @inheritDoc
     */
    public function __construct(array $config = [], ?CMSApplication $app = null)
    {
        if (version_compare(JVERSION, '5.9999.9999', 'lt')) {
            // Joomla 4 and 5: legacy plugin initialisation with a Dispatcher
            // object. Joomla 4 takes it by reference, so pass a variable.
            $dispatcher = $app?->getDispatcher();
            parent::__construct($dispatcher, $config);
        } else {
            // Joomla 6+: plugin initialisation with just the plugin config.
            parent::__construct($config);
        }

        if ($app !== null) {
            $this->setApplication($app);
        }
    }

    /**
     * Joomla event subscriptions. The CMS captcha pipeline dispatches
     * `onInit`, `onDisplay`, and `onCheckAnswer` via the legacy plugin
     * call-method path (so we don't need to bind them here), but we
     * declare an empty subscriber list for forward-compatibility with
     * Joomla 6+ which prefers explicit subscriptions.
     *
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [];
    }

    /**
     * Initialises the CAPTCHA: registers the loader script with the
     * document so it is included exactly once per page render.
     *
     * @param string $id Field id (Joomla supplies one per CAPTCHA field).
     */
    public function onInit(string $id = 'captchala_1'): bool
    {
        if ($this->assetsInitialised) {
            return true;
        }

        $app = $this->getApplication();
        if (!$app instanceof CMSWebApplicationInterface) {
            return false;
        }

        $document = $app->getDocument();
        if (!$document instanceof HtmlDocument) {
            return false;
        }

        // Inject the small client glue from media/js/.
        $wam = $document->getWebAssetManager();
        $wam->registerAndUseScript(
            'plg_captcha_captchala.init',
            'plg_captcha_captchala/captchala-init.js',
            [],
            ['defer' => true]
        );

        $this->assetsInitialised = true;

        return true;
    }

    /**
     * Renders the CAPTCHA widget HTML for the given field.
     *
     * @param string|null $name  Form field name (unused — CaptchaLa uses a fixed
     *                           hidden input named `captchala_token`).
     * @param string      $id    Field id.
     * @param string      $class Optional additional CSS class for the wrapper.
     */
    public function onDisplay(
        ?string $name = null,
        string $id = 'captchala_1',
        string $class = ''
    ): string {
        $this->loadLanguage('plg_captcha_captchala');

        $appKey    = trim((string) $this->params->get('app_key', ''));
        $appSecret = trim((string) $this->params->get('app_secret', ''));

        if ($appKey === '' || $appSecret === '') {
            return $this->renderConfigError();
        }

        // Skip CAPTCHA for trusted (logged-in) users when configured.
        if ($this->shouldSkipForUser()) {
            return '';
        }

        $action = $this->resolveAction();

        try {
            $serverToken = $this->getServerToken($appKey, $appSecret, $action);
        } catch (Throwable $e) {
            return $this->renderConfigError();
        }

        if ($serverToken === '') {
            return $this->renderConfigError();
        }

        $product = (string) $this->params->get('product', 'bind');
        if (!\in_array($product, ['bind', 'popup', 'float', 'embed'], true)) {
            $product = 'bind';
        }
        $lang = trim((string) $this->params->get('lang', 'auto'));

        $opts = ['product' => $product];
        if ($lang !== '' && $lang !== 'auto') {
            $opts['lang'] = $lang;
        }

        $widget = Widget::renderHtml($appKey, $serverToken, $action, $opts);
        if ($product === 'bind') {
            // In bind mode the challenge opens from the submit button and
            // nothing is mounted in the div, so drop the attribute that makes
            // the loader draw a placeholder bar there.
            $widget = str_replace(' data-captchala ', ' ', $widget);
        }

        $wrapperClass = trim('captchala-widget ' . $class);
        $wrapperId    = htmlspecialchars($id, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return sprintf(
            '<div class="%s" id="%s">%s</div>',
            htmlspecialchars($wrapperClass, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $wrapperId,
            $widget
        );
    }

    /**
     * Server-side validation of the user's answer.
     *
     * @param string|null $code The value posted by the form. Joomla passes the
     *                          named CAPTCHA field's value here; we ignore it
     *                          and read `captchala_token` from the request
     *                          directly, mirroring how the SDK injects it.
     *
     * @throws RuntimeException When validation fails. Joomla converts this
     *                          into a form-level error displayed to the user.
     */
    public function onCheckAnswer(?string $code = null): bool
    {
        $this->loadLanguage('plg_captcha_captchala');

        // Skip CAPTCHA for trusted (logged-in) users when configured.
        if ($this->shouldSkipForUser()) {
            return true;
        }

        $appKey    = trim((string) $this->params->get('app_key', ''));
        $appSecret = trim((string) $this->params->get('app_secret', ''));

        if ($appKey === '' || $appSecret === '') {
            throw new RuntimeException(
                Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_CONFIG_MISSING')
            );
        }

        $app = $this->getApplication();
        $token = '';

        if ($app instanceof CMSWebApplicationInterface) {
            $token = (string) $app->getInput()->post->getString('captchala_token', '');
        }

        if ($token === '' && is_string($code)) {
            $token = trim($code);
        }

        if ($token === '') {
            throw new RuntimeException(Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_EMPTY'));
        }

        try {
            // The visitor IP is not sent: behind a proxy or CDN the address
            // seen here can differ from the one the browser used.
            $result = $this->client($appKey, $appSecret)->validate($token, false, null);
        } catch (Throwable $e) {
            throw new RuntimeException(Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_SERVICE_UNAVAILABLE'));
        }

        if (!$result->isValid()) {
            throw new RuntimeException($this->errorMessage($result->getError()));
        }

        // The token must have been issued for this kind of form.
        $solvedFor = $result->getAction();
        // (CaptchaLa's public test keys answer with the action "test".)
        $isTestKey = str_starts_with($appKey, 'test_');
        if ($solvedFor !== null && $solvedFor !== '' && $solvedFor !== $this->resolveAction() && !$isTestKey) {
            throw new RuntimeException($this->errorMessage('action_mismatch'));
        }

        return true;
    }

    /**
     * Maps an API error code to a translated, user-facing message.
     * Raw codes are never shown to visitors.
     */
    private function errorMessage(?string $code): string
    {
        switch ((string) $code) {
            case 'token_expired':
                return Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_TOKEN_EXPIRED');
            case 'token_consumed':
                return Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_TOKEN_CONSUMED');
            case 'action_mismatch':
            case 'hostname_mismatch':
                return Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_MISMATCH');
            case 'request_failed':
                return Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_SERVICE_UNAVAILABLE');
            case 'rate_limit_exceeded':
                return Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_RATE_LIMIT');
            case 'invalid_app_key':
            case 'invalid_app_secret':
            case 'app_not_found':
            case 'app_disabled':
                return Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_CONFIG_MISSING');
            default:
                return Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_GENERIC');
        }
    }

    /**
     * Builds an SDK client from the configured credentials.
     */
    private function client(string $appKey, string $appSecret): Client
    {
        return new Client($appKey, $appSecret);
    }

    /**
     * No-op: kept for parity with other Joomla CAPTCHA plugins (e.g.
     * altcha) that perform per-field setup at form-build time.
     */
    public function onSetupField(CaptchaField $field, SimpleXMLElement $element): void
    {
        // No-op.
    }

    /**
     * Issues (and caches) a one-shot server token for the resolved action.
     */
    private function getServerToken(string $appKey, string $appSecret, string $action): string
    {
        if (isset($this->serverTokenCache[$action])) {
            return $this->serverTokenCache[$action];
        }

        // Not bound to the visitor IP: behind a proxy or private relay the
        // address seen here can differ from the one the browser uses.
        $result = $this->client($appKey, $appSecret)->issueServerToken(
            $action,
            null,
            self::TOKEN_TTL,
            null,
            $this->getCurrentUserId()
        );

        if (!$result->isOk()) {
            return '';
        }

        $token = (string) $result->getToken();
        $this->serverTokenCache[$action] = $token;

        return $token;
    }

    /**
     * Maps the active Joomla request context to a CaptchaLa action.
     *
     * Joomla form context detection:
     * - `com_users` + view=login           → Action::LOGIN
     * - `com_users` + view=registration    → Action::REGISTER
     * - `com_users` + view=remind/reset    → Action::LOST_PASSWORD
     * - `com_contact`                      → Action::CONTACT_FORM
     * - everything else                    → Action::GENERIC_FORM
     */
    private function resolveAction(): string
    {
        $app = $this->getApplication();
        if (!$app instanceof CMSWebApplicationInterface) {
            return Action::GENERIC_FORM;
        }

        $input  = $app->getInput();
        $option = (string) $input->getCmd('option', '');
        $view   = (string) $input->getCmd('view', '');
        $task   = (string) $input->getCmd('task', '');

        if ($option === 'com_users') {
            if ($view === 'login' || $task === 'user.login') {
                return Action::LOGIN;
            }
            if ($view === 'registration' || $task === 'registration.register') {
                return Action::REGISTER;
            }
            if (
                $view === 'remind' || $view === 'reset'
                || str_starts_with($task, 'remind.')
                || str_starts_with($task, 'reset.')
            ) {
                return Action::LOST_PASSWORD;
            }

            return Action::GENERIC_FORM;
        }

        if ($option === 'com_contact') {
            return Action::CONTACT_FORM;
        }

        return Action::GENERIC_FORM;
    }

    /**
     * Whether to bypass the CAPTCHA for the current visitor based on the
     * `skip_logged_in` setting.
     */
    private function shouldSkipForUser(): bool
    {
        if ((int) $this->params->get('skip_logged_in', 1) !== 1) {
            return false;
        }

        try {
            $user = Factory::getApplication()->getIdentity();
        } catch (Throwable $e) {
            return false;
        }

        return $user !== null && !$user->guest;
    }

    /**
     * Returns the current user id as a string, for `bind_uid` on server
     * tokens. Guests yield null.
     */
    private function getCurrentUserId(): ?string
    {
        try {
            $user = Factory::getApplication()->getIdentity();
        } catch (Throwable $e) {
            return null;
        }

        if ($user === null || $user->guest || (int) $user->id <= 0) {
            return null;
        }

        return (string) (int) $user->id;
    }

    /**
     * Builds the inline error message rendered when the plugin is missing
     * its credentials. Returned as `aria-live` so screen readers pick it up.
     */
    private function renderConfigError(): string
    {
        $message = Text::_('PLG_CAPTCHA_CAPTCHALA_ERROR_CONFIG_MISSING');

        return sprintf(
            '<div class="captchala-config-error alert alert-danger" role="alert" aria-live="polite">%s</div>',
            htmlspecialchars($message, ENT_QUOTES | ENT_HTML5, 'UTF-8')
        );
    }
}
