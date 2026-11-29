<?php
/*
 * @package     plg_captcha_captchala
 * @copyright   (C) 2026 CaptchaLa
 * @license     GPL-2.0-or-later
 */

declare(strict_types=1);

defined('_JEXEC') or die;

// Bundled dependencies (CaptchaLa PHP SDK).
if (!class_exists(\Captchala\Client::class, false) && is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

use Captchala\Plugin\Captcha\Captchala\Extension\Captchala;
use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            static function (Container $container) {
                $plugin = new Captchala(
                    (array) PluginHelper::getPlugin('captcha', 'captchala'),
                    Factory::getApplication()
                );

                return $plugin;
            }
        );
    }
};
