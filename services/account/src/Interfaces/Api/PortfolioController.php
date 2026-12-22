<?php

declare(strict_types=1);

namespace Gnango\Account\Interfaces\Api;

use Gnango\Account\Application\Portfolio;
use Gnango\Account\Domain\PortfolioLink;
use Gnango\Kernel\Http\GatewayActorResolver;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The private portfolio, for whoever holds a valid link (24 hours). */
#[AsController]
#[Route('/api/v1')]
final readonly class PortfolioController
{
    public function __construct(private GatewayActorResolver $actors, private Portfolio $portfolio, private string $name, private string $email, private string $calendlyUrl, private string $contentFile)
    {
    }

    #[Route('/admin/portfolio-links', methods: ['POST'])]
    public function createLink(Request $request): JsonResponse
    {
        [$url, $expires] = $this->portfolio->createLink($this->actors->resolve($request));

        return new JsonResponse(['url' => $url, 'expires_at' => $expires->format(\DATE_ATOM)], 201, ['Cache-Control' => 'no-store']);
    }

    #[Route('/meta/portfolio', methods: ['GET'])]
    public function read(Request $request): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $token = $request->query->get('token');
        $verdict = $this->portfolio->check(is_string($token) ? substr($token, 0, 200) : '');
        if ($verdict !== PortfolioLink::VALID) {
            $expired = $verdict === PortfolioLink::EXPIRED;

            return new JsonResponse([
                'type' => 'https://docs.gnango.app/problems/portfolio-link',
                'title' => $expired ? 'Link expired' : 'Link not found',
                'status' => $expired ? 410 : 404,
                'code' => $expired ? 'LINK_EXPIRED' : 'LINK_INVALID',
            ], $expired ? 410 : 404, $headers + ['Content-Type' => 'application/problem+json']);
        }

        return new JsonResponse(['i18n' => $this->content('i18n'), 'data' => ['name' => $this->name, 'email' => $this->email, 'calendly' => $this->calendlyUrl] + $this->content('data')], 200, $headers);
    }

    /**
     * The portfolio's texts and data live in a JSON file outside the repository (PORTFOLIO_CONTENT_FILE): they are personal.
     *
     * @return array<string, mixed>
     */
    private function content(string $part): array
    {
        if ($this->contentFile === '' || !is_file($this->contentFile)) {
            return [];
        }
        $all = json_decode((string) file_get_contents($this->contentFile), true);
        $section = is_array($all) ? ($all[$part] ?? []) : [];

        return is_array($section) ? $section : [];
    }
}
