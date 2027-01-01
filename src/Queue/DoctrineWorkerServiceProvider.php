<?php namespace Libs\Utils\Queue;
/**
 * Copyright 2026 OpenStack Foundation
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 * http://www.apache.org/licenses/LICENSE-2.0
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 **/

use Doctrine\Persistence\ManagerRegistry;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Registers the doctrine:queue:work command and the worker it runs. The application registers this provider and
 * names the entity manager its jobs use in config('queue.doctrine_worker.manager').
 */
class DoctrineWorkerServiceProvider extends ServiceProvider
{
    public const ManagerConfigKey = 'queue.doctrine_worker.manager';

    public function register(): void
    {
        $this->app->singleton(
            DoctrineWorker::class,
            function (Application $app): DoctrineWorker {
                $manager = $app['config']->get(self::ManagerConfigKey);
                // the default manager of the registry is not always the one the jobs use (summit-api's is 'config')
                if (!is_string($manager) || $manager === '') {
                    throw new InvalidArgumentException(
                        sprintf("Set %s to the name of the entity manager the queued jobs use.", self::ManagerConfigKey)
                    );
                }

                // a name the registry does not have would fail every setup: the worker would run and pop nothing
                $registry = $app[ManagerRegistry::class];
                if (!array_key_exists($manager, $registry->getManagerNames())) {
                    throw new InvalidArgumentException(
                        sprintf("%s names the entity manager %s, which the registry does not have.", self::ManagerConfigKey, $manager)
                    );
                }

                // the reset Laravel gives queue:work between jobs, read from its worker so it follows the installed
                // Laravel version (13 can also forget the sticky connections, when Worker::$flushStickyConnections is on)
                $resetScope = (fn() => $this->resetScope)->call($app->make('queue.worker'));

                return new DoctrineWorker(
                    $app['queue'],
                    $app['events'],
                    $app[ExceptionHandler::class],
                    fn(): bool => $app->isDownForMaintenance(),
                    $registry,
                    $manager,
                    $resetScope
                );
            }
        );

        $this->app->singleton(
            DoctrineWorkCommand::class,
            fn(Application $app): DoctrineWorkCommand => new DoctrineWorkCommand($app[DoctrineWorker::class], $app['cache.store'])
        );
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([DoctrineWorkCommand::class]);
        }
    }
}
