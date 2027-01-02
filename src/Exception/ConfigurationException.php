<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The connection or type configuration is wrong: credentials the server
 * rejects, a database it does not have, an unparsable DSN, an unknown
 * driver, scheme, charset or type name, a TLS option that the driver
 * cannot apply. Retrying does not help.
 *
 * Implemented by the final failures CredentialsRejectedException (6012),
 * DatabaseNotFoundException (6013), InvalidDsnException (6016),
 * UnknownDsnSchemeException (6017), ConnectionNotConfiguredException
 * (6018), InvalidCharsetException (6019), UnknownDriverException (6020),
 * UnusableTlsOptionException (6021) and UnknownTypeException (6121). Until
 * 5.2 it was one class with these codes except 6021 (ADR-017); a catch of
 * this name keeps working.
 *
 * Preconditions: none.
 *
 * Thread-safety: not applicable (interface).
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\DsnParser;
 * use KaririCode\Database\Exception\ConfigurationException;
 *
 * try {
 *     (new DsnParser())->parse('oracle://db/shop');
 * } catch (ConfigurationException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6017);   // unknown scheme: retrying does not help
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; ADR-017; SPEC-001 §12.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110
 * @since 4.3.0
 *
 * @api
 */
interface ConfigurationException extends DatabaseException, Configuration {}
