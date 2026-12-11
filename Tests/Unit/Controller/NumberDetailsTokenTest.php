<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Controller;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/** MED-4: the number details modal shows the inbound URL (secret token) only to who may edit the number. */
#[Group('area:plugin-settings')]
#[Group('risk:CRITICO')]
class NumberDetailsTokenTest extends TestCase
{
    /** number-details-token · view-only user: the rendered modal has no URL and no token. */
    public function testViewerDoesNotSeeToken(): void
    {
        $html = $this->render(false);

        $this->assertStringNotContainsString('SECRET-TOKEN-XYZ', $html);
    }

    /** number-details-token · editor: the URL with the token is shown (the feature still works). */
    public function testEditorSeesToken(): void
    {
        $this->assertStringContainsString('SECRET-TOKEN-XYZ', $this->render(true));
    }

    private function render(bool $canEdit): string
    {
        $dir    = dirname(__DIR__, 3).'/Resources/views/Number';
        $loader = new ArrayLoader([
            '@MauticInfobip/Number/details.html.twig' => file_get_contents($dir.'/details.html.twig'),
            '@MauticInfobip/Number/_badges.html.twig' => '',
        ]);
        $twig = new Environment($loader, ['autoescape' => false, 'strict_variables' => false]);
        $twig->addFilter(new TwigFilter('trans', fn ($s) => $s));
        $twig->addFunction(new TwigFunction('url', fn ($r, $p = []) => 'https://x/'.$r.'/'.($p['token'] ?? '')));
        $twig->addFunction(new TwigFunction('path', fn ($r, $p = []) => '/'.$r));

        $number = new InfobipNumber();
        $number->setName('n');
        (new \ReflectionProperty(InfobipNumber::class, 'reportToken'))->setValue($number, 'SECRET-TOKEN-XYZ');

        return $twig->render('@MauticInfobip/Number/details.html.twig', ['entity' => $number, 'canEdit' => $canEdit]);
    }
}
