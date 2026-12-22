<?php namespace services\utils;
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

use Doctrine\DBAL\Exception\RetryableException;

/**
 * Class TransactionLostException
 * @package services\utils
 *
 * The connection lost the transaction of the outermost transaction() call while its callback was still running:
 * doctrine/dbal closed the connection after a ConnectionLost, or MySQL rolled the transaction back on a deadlock,
 * and the callback caught that failure and went on.
 * Nothing was flushed or committed. DoctrineTransactionService retries the whole unit of work, like any other
 * RetryableException; the caller gets this exception once the retries are used up.
 */
final class TransactionLostException extends \RuntimeException implements RetryableException
{
}
