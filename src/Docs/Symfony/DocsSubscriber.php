<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Symfony;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use SwastikCodes\Docs;
use SwastikCodes\Docs\HttpFoundation;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;

/**
 * Answers the pages' requests before routing and the firewall run, and keeps
 * their headers as they are when other kernel.response listeners run.
 *
 * @internal
 */
final class DocsSubscriber implements EventSubscriberInterface
{
    private ?Docs $docs = null;

    /** @param array<string, mixed> $config */
    public function __construct(
        private array $config,
        private RouterInterface $router,
        private string $projectDir,
        private ?ContainerInterface $nelmio = null,
        private ?LoggerInterface $logger = null,
        private ?object $accessMap = null,
        private ?object $firewallMap = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 256],
            KernelEvents::RESPONSE => ['onResponse', -1024],
        ];
    }

    public function docs(): Docs
    {
        if ($this->docs !== null) {
            return $this->docs;
        }
        if ($this->logger !== null) {
            $logger = $this->logger;
            Docs::$logger ??= static fn (string $m) => $logger->warning($m);
        }
        $c = $this->config;
        $options = array_filter([
            'prefix' => $c['prefix'] ?? null,
            'spec_file' => $c['spec_file'] ?? null,
            'scan' => $c['scan'] ?? null,
            'config' => $c['config'] ?? null,
            'title' => $c['title'] ?? null,
            'version' => $c['version'] ?? null,
            'description' => $c['description'] ?? null,
            'auth' => $c['auth'] ?? null,
            'operations' => $c['operations'] ?? [],
            'csp' => $c['csp'] ?? true,
            'detect_auth' => $c['detect_auth'] ?? true,
            'infer_request' => $c['infer_request'] ?? true,
        ], static fn ($v) => $v !== null && $v !== []);
        $options['base_path'] = $this->projectDir;
        if (!isset($options['spec_file']) && empty($options['scan'])) {
            if (($c['use_nelmio'] ?? true) && $this->nelmio !== null && $this->nelmio->has('default')) {
                $nelmio = $this->nelmio;
                $options['spec'] = static fn () => $nelmio->get('default')->generate();
            } else {
                $router = $this->router;
                $flags = Docs::flags($options);
                $accessMap = $this->accessMap;
                $firewallMap = $this->firewallMap;
                $options['routes'] = static fn (): array => RouteReader::routes($router, $flags, $accessMap, $firewallMap);
                $options['hint'] = 'No routes were found yet. Add controllers with #[Route] attributes, or set `swastik_codes.spec_file`.';
            }
        }

        return $this->docs = new Docs($options);
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $r = HttpFoundation::handle($this->docs(), $event->getRequest());
        if ($r !== null) {
            $event->getRequest()->attributes->set('_swc_response', $r);
            $event->getRequest()->attributes->set('_stateless', true);
            $event->setResponse(HttpFoundation::toResponse($r));
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        $r = $event->getRequest()->attributes->get('_swc_response');
        if ($r instanceof Docs\Response) {
            $event->setResponse(HttpFoundation::toResponse($r));
        }
    }
}
