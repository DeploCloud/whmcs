<?php

/** Smarty as WHMCS sets it up: nothing is escaped by itself (E75), and emails have a tight policy (L88, E77). */
final class Template
{
    private const MODIFIERS = ['escape', 'count', 'urlencode', 'ucfirst', 'date_format'];
    private const FUNCTIONS = ['isset', 'empty', 'count', 'sizeof', 'in_array', 'is_array', 'time', 'nl2br'];

    /** @param string $compiled the folder of the compiled templates: warnings inside /tmp/bench/theme do not count */
    public static function render(string $template, array $vars, string $compiled): string
    {
        $smarty = class_exists('Smarty\Smarty') ? new Smarty\Smarty() : new Smarty();
        $smarty->setCompileDir("/tmp/bench/$compiled");
        $smarty->setTemplateDir('/themes');
        if ($compiled === 'mail') {
            self::restrict($smarty);
        }
        if ($compiled === 'theme') {
            $smarty->registerPlugin('function', 'lang', fn (array $args): string => (string) new Words($args['key']));
            foreach (['strtolower', 'nl2br', 'substr', 'in_array', 'is_array', 'routePath', 'file_exists', 'addslashes'] as $function) {
                class_exists('Smarty\Smarty') && $smarty->registerPlugin('modifier', $function, $function);
            }
        }
        $smarty->assign($vars);
        return $smarty->fetch($template);
    }

    private static function restrict(object $smarty): void
    {
        $class = class_exists('Smarty\Security') ? 'Smarty\Security' : 'Smarty_Security';
        $policy = new $class($smarty);
        foreach (['php_functions' => self::FUNCTIONS, 'php_modifiers' => self::MODIFIERS, 'allowed_modifiers' => self::MODIFIERS,
            'disabled_tags' => ['block', 'function', 'include'], 'static_classes' => null, 'streams' => null, 'allow_super_globals' => false] as $name => $value) {
            property_exists($policy, $name) && $policy->$name = $value;
        }
        $smarty->enableSecurity($policy);
    }
}
