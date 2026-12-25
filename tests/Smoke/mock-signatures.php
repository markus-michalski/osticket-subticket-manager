<?php

/**
 * Prints the signatures of classes and functions as JSON, for
 * MockSignatureTest. Mocks and osTicket use the same names, so each side needs
 * a process of its own.
 *
 *   php mock-signatures.php mocks               everything tests/mocks defines
 *   php mock-signatures.php osticket < mocks    the same names in osTicket
 */

declare(strict_types=1);

/**
 * @return array{static: bool, parameters: array<int, string>}
 */
function signature(ReflectionFunctionAbstract $function): array
{
    return [
        'static' => $function instanceof ReflectionMethod && $function->isStatic(),
        'parameters' => array_map(function (ReflectionParameter $parameter): string {
            return ($parameter->isVariadic() ? 'variadic' : ($parameter->isOptional() ? 'optional' : 'required'))
                . ($parameter->isPassedByReference() ? ' by reference' : '');
        }, $function->getParameters()),
    ];
}

/**
 * Constructors are left out: osTicket loads its objects from the database, the
 * tests create them.
 *
 * @param class-string $name
 * @param array<int, string>|null $methods All methods the class itself declares if null
 * @param array<int, string>|null $constants
 * @return array{methods: array<string, mixed>, constants: array<string, mixed>}
 */
function describe(string $name, ?array $methods = null, ?array $constants = null): array
{
    $class = new ReflectionClass($name);
    if ($methods === null) {
        $methods = [];
        foreach ($class->getMethods() as $method) {
            if ($method->isUserDefined() && !$method->isConstructor()) {
                $methods[] = $method->getName();
            }
        }
        $constants = array_keys($class->getConstants());
    }

    $result = ['methods' => [], 'constants' => []];
    foreach ($methods as $method) {
        if ($class->hasMethod($method)) {
            $result['methods'][$method] = signature($class->getMethod($method));
        } elseif ($class->hasMethod('__callStatic')) {
            $result['methods'][$method] = '__callStatic';
        } else {
            $result['methods'][$method] = null;
        }
    }
    foreach ((array)$constants as $constant) {
        $result['constants'][$constant] = $class->hasConstant($constant) ? $class->getConstant($constant) : null;
    }

    return $result;
}

$result = ['classes' => [], 'functions' => []];

if (($argv[1] ?? '') === 'mocks') {
    $classes = get_declared_classes();
    $functions = get_defined_functions()['user'];
    foreach ((array)glob(dirname(__DIR__) . '/mocks/*.php') as $file) {
        require_once (string)$file;
    }

    // Helpers of the tests are named MockXyz or anonymous and have no counterpart
    foreach (array_diff(get_declared_classes(), $classes) as $name) {
        if (strpos($name, 'Mock') !== 0 && strpos($name, '@anonymous') === false) {
            $result['classes'][$name] = describe($name);
        }
    }
    foreach (array_diff(get_defined_functions()['user'], $functions) as $name) {
        $result['functions'][$name] = signature(new ReflectionFunction($name));
    }
} else {
    /** @var array{classes: array<string, array{methods: array<string, mixed>, constants: array<string, mixed>}>, functions: array<string, mixed>} $mocks */
    $mocks = json_decode((string)stream_get_contents(STDIN), true);
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    chdir('/var/www/html');
    require '/var/www/html/main.inc.php';
    foreach (['plugin', 'ticket', 'staff', 'dept', 'role', 'app', 'queue', 'http', 'message', 'forms'] as $file) {
        require_once INCLUDE_DIR . "class.$file.php";
    }

    foreach ($mocks['classes'] as $name => $mock) {
        $result['classes'][$name] = class_exists($name)
            ? describe($name, array_keys($mock['methods']), array_keys($mock['constants']))
            : null;
    }
    foreach (array_keys($mocks['functions']) as $name) {
        $result['functions'][$name] = function_exists($name) ? signature(new ReflectionFunction($name)) : null;
    }
}

echo json_encode($result);
