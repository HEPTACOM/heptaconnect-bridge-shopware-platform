<?php

declare(strict_types=1);

namespace Heptacom\HeptaConnect\Bridge\ShopwarePlatform;

use Composer\Autoload\ClassLoader;
use Heptacom\HeptaConnect\Bridge\ShopwarePlatform\Bundle as Bridge;
use Heptacom\HeptaConnect\Bridge\ShopwarePlatform\DependencyInjection\AbstractIntegrationExtension;
use Heptacom\HeptaConnect\Bridge\ShopwarePlatform\DependencyInjection\CompilerPass\RemoveBusMonitoring;
use Heptacom\HeptaConnect\Bridge\ShopwarePlatform\DependencyInjection\CompilerPass\RemoveEntityCache;
use Heptacom\HeptaConnect\Bridge\ShopwarePlatform\DependencyInjection\CompilerPass\SubstituteSystemConfigService;
use Heptacom\HeptaConnect\Storage\ShopwareDal\MigrationSource as DalStorageMigrationSource;
use Shopware\Core\Framework\Migration\MigrationCollectionLoader;
use Shopware\Core\Framework\Migration\MigrationSource;
use Shopware\Core\Framework\Parameter\AdditionalBundleParameters;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\DbalKernelPluginLoader;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\KernelPluginLoader;
use Shopware\Core\Kernel;
use Sourceability\Instrumentation\Bundle\SourceabilityInstrumentationBundle;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

class AbstractIntegration extends Plugin
{
    private ?Bridge $bridge = null;

    private ?SourceabilityInstrumentationBundle $instrumentationBundle = null;

    public function getAdditionalBundles(AdditionalBundleParameters $parameters): array
    {
        return [
            $this->getBridge(),
            $this->getInstrumentationBundle(),
        ];
    }

    public function getBridge(): Bridge
    {
        if (!$this->bridge instanceof Bridge) {
            $this->bridge = new Bridge();
        }

        return $this->bridge;
    }

    public function getInstrumentationBundle(): SourceabilityInstrumentationBundle
    {
        if (!$this->instrumentationBundle instanceof SourceabilityInstrumentationBundle) {
            $this->instrumentationBundle = new SourceabilityInstrumentationBundle();
        }

        return $this->instrumentationBundle;
    }

    public function install(InstallContext $installContext): void
    {
        $this->replaceMigrationCollection($installContext);
    }

    public function update(UpdateContext $updateContext): void
    {
        $this->replaceMigrationCollection($updateContext);
    }

    public function activate(ActivateContext $activateContext): void
    {
        $this->replaceMigrationCollection($activateContext);
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new RemoveBusMonitoring());
        $container->addCompilerPass(new RemoveEntityCache());
        $container->addCompilerPass(
            new SubstituteSystemConfigService(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            -1000
        );

        $container->setParameter('shopware.admin_worker.enable_admin_worker', false);
    }

    protected function createContainerExtension()
    {
        return new AbstractIntegrationExtension($this->getName());
    }

    protected function registerMigrationPath(ContainerBuilder $container): void
    {
        $migrationPaths = [];

        foreach ((new DalStorageMigrationSource())->getSourceDirectories() as $dalStorageMigrationPath => $migrationNamespace) {
            $migrationPaths[$dalStorageMigrationPath] = $migrationNamespace;
        }

        $bridgeMigrationPath = $this->getBridge()->getMigrationPath();
        $integrationMigrationPath = $this->getMigrationPath();

        if (\is_dir($bridgeMigrationPath)) {
            $migrationPaths[$bridgeMigrationPath] = $this->getBridge()->getMigrationNamespace();
        }

        if (\is_dir($integrationMigrationPath)) {
            $migrationPaths[$integrationMigrationPath] = $this->getMigrationNamespace();
        }

        $container->register(MigrationSource::class . '_' . $this->getName(), MigrationSource::class)
            ->addArgument($this->getName())
            ->addArgument($migrationPaths)
            ->addTag('shopware.migration_source')
        ;
    }

    protected function replaceMigrationCollection(InstallContext $installContext): void
    {
        $container = $this->getLifecycleContainer();

        $migrationLoader = $container->get(MigrationCollectionLoader::class);

        if (!$migrationLoader instanceof MigrationCollectionLoader) {
            throw new \LogicException('The lifecycle container has no migration collection loader');
        }

        $collection = $migrationLoader->collect($this->getName());
        $collection->sync();

        $reflectionProperty = new \ReflectionProperty(InstallContext::class, 'migrationCollection');
        $reflectionProperty->setAccessible(true);
        $reflectionProperty->setValue($installContext, $collection);
    }

    protected function getLifecycleContainer(): ContainerInterface
    {
        /** @var ContainerInterface|null $pluginContainer */
        $pluginContainer = $this->container;

        if ($pluginContainer === null) {
            throw new \LogicException('The plugin has no container yet');
        }

        $projectDir = $this->getStringParameter($pluginContainer, 'kernel.project_dir');
        $currentEnv = $this->getStringParameter($pluginContainer, 'kernel.runtime_environment');

        if ($pluginContainer->hasParameter('kernel.vendor_dir')) {
            $vendorDir = $this->getStringParameter($pluginContainer, 'kernel.vendor_dir');
        } else {
            $vendorDir = $projectDir . '/vendor/';
        }

        $pluginLoader = new DbalKernelPluginLoader(
            require $vendorDir . '/autoload.php',
            null,
            Kernel::getConnection()
        );

        $kernel = new class($projectDir, $pluginLoader, $this, $currentEnv) extends Kernel {
            private AbstractIntegration $plugin;

            public function __construct(
                string $projectDir,
                KernelPluginLoader $pluginLoader,
                AbstractIntegration $plugin,
                string $currentEnv
            ) {
                parent::__construct($currentEnv, false, $pluginLoader, \uniqid(), Kernel::SHOPWARE_FALLBACK_VERSION, null, $projectDir);
                $this->plugin = $plugin;
            }

            public function registerBundles()
            {
                $bundles = [];

                foreach (parent::registerBundles() as $bundle) {
                    $bundles[] = $bundle->getName();

                    yield $bundle;
                }

                if (!\in_array($this->plugin->getName(), $bundles, true)) {
                    yield $this->plugin;
                }

                if (!\in_array($this->plugin->getBridge()->getName(), $bundles, true)) {
                    yield $this->plugin->getBridge();
                }

                if (!\in_array($this->plugin->getInstrumentationBundle()->getName(), $bundles, true)) {
                    yield $this->plugin->getInstrumentationBundle();
                }
            }

            protected function buildContainer()
            {
                /** @var ContainerBuilder $container */
                $container = parent::buildContainer();

                $definition = $container->getDefinition(MigrationCollectionLoader::class);
                $definition->setPublic(true);
                $container->setDefinition(MigrationCollectionLoader::class, $definition);

                return $container;
            }

            protected function getKernelParameters(): array
            {
                $kernelParameters = parent::getKernelParameters();
                $classLoaderFile = (new \ReflectionClass(ClassLoader::class))->getFileName();

                if (!\is_string($classLoaderFile)) {
                    throw new \LogicException('The composer class loader is not loaded from a file');
                }

                $kernelParameters['kernel.vendor_dir'] = \dirname($classLoaderFile, 2);

                return $kernelParameters;
            }
        };

        $kernel->boot();

        return $kernel->getContainer();
    }

    private function getStringParameter(ContainerInterface $container, string $name): string
    {
        $value = $container->getParameter($name);

        if (!\is_string($value)) {
            throw new \LogicException(\sprintf('The container parameter %s is no string', $name));
        }

        return $value;
    }
}
