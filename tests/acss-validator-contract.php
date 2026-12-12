<?php

// phpcs:disable PSR1.Files.SideEffects, Squiz.Classes.ValidClassName.NotPascalCase, Squiz.Classes.ValidClassName.NotCamelCaps, PSR1.Methods.CamelCapsMethodName.NotCamelCaps

declare(strict_types=1);

namespace Automatic_CSS\Model {
    /** Independently authored incompatible validator fixture, never the supplied plugin. */
    class Database_Settings
    {
        private function get_validated_setting($id, $values, $options, $default)
        {
            throw new \RuntimeException('An unaudited validator must never be invoked.');
        }
    }
}
namespace {
    require '/var/www/html/wp-content/plugins/etchwp-mcp/includes/AcssAbilities.php';
    $validate = new ReflectionMethod(\EtchWpMcp\AcssAbilities::class, 'validate');
    try {
        $validate->invoke(null, [], [], []);
        throw new RuntimeException('Changed ACSS validator must fail closed.');
    } catch (InvalidArgumentException $error) {
        if (!str_contains($error->getMessage(), 'validation contract changed')) {
            throw $error;
        }
    }
    echo "PASS fixture Changed private ACSS validator is rejected before invocation\n";
}
