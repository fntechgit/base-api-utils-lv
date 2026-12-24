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

/**
 * Class AmbiguousCommitException
 * @package services\utils
 *
 * The COMMIT of the outermost transaction failed after it was sent to the server, so the transaction may or may
 * not be durable. DoctrineTransactionService does not run the callback again; callers (queue jobs especially) must
 * reconcile the state instead of retrying. The driver exception is kept as the previous exception.
 */
final class AmbiguousCommitException extends \RuntimeException
{
}
