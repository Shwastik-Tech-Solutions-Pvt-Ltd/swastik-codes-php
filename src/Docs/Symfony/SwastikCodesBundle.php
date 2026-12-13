<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Symfony;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Symfony 6.4+: add it to config/bundles.php and open /swc/docs.
 *
 *     SwastikCodes\Docs\Symfony\SwastikCodesBundle::class => ['all' => true],
 *
 * config/packages/swastik_codes.yaml (all optional):
 *
 *     swastik_codes:
 *         prefix: /swc
 *         title: Example Store API
 */
final class SwastikCodesBundle extends AbstractBundle
{
    protected string $extensionAlias = 'swastik_codes';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('enabled')->defaultTrue()->info('false turns the pages off')->end()
                ->scalarNode('prefix')->defaultValue('/swc')->info("where the pages live: /swc gives /swc/docs; / gives /docs")->end()
                ->scalarNode('spec_file')->defaultNull()->info('your own OpenAPI document (JSON), used instead of NelmioApiDocBundle or your routes')->end()
                ->arrayNode('scan')->scalarPrototype()->end()->info('directories for zircote/swagger-php to scan')->end()
                ->scalarNode('config')->defaultNull()->info('path to swastik-codes.json (default: the project directory)')->end()
                ->scalarNode('title')->defaultNull()->end()
                ->scalarNode('version')->defaultNull()->end()
                ->scalarNode('description')->defaultNull()->end()
                ->scalarNode('auth')->defaultNull()->info("sign-in for every route: bearer, basic or apiKey:header:X-Api-Key (turns detection off)")->end()
                ->variableNode('detect_auth')->defaultTrue()->info('find sign-in per route (#[IsGranted], access_control, the firewall): true, false, or a list of extra authenticator / class names')->end()
                ->booleanNode('infer_request')->defaultTrue()->info("read each controller's code for the fields it reads and the statuses it answers")->end()
                ->booleanNode('use_nelmio')->defaultTrue()->info('use the NelmioApiDocBundle document when the bundle is installed')->end()
                ->variableNode('operations')->defaultValue([])->info('"METHOD /path" => summary, description, tag, hidden, body, responses, auth')->end()
                ->booleanNode('csp')->defaultTrue()->end()
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!$config['enabled']) {
            return;
        }
        $container->services()
            ->set('swastik_codes.docs_subscriber', DocsSubscriber::class)
                ->args([
                    $config,
                    service('router'),
                    param('kernel.project_dir'),
                    service('nelmio_api_doc.generator_locator')->nullOnInvalid(),
                    service('logger')->nullOnInvalid(),
                    service('security.access_map')->nullOnInvalid(),
                    service('security.firewall.map')->nullOnInvalid(),
                ])
                ->tag('kernel.event_subscriber');
    }
}
