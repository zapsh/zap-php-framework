<?php

namespace zap\validator;

use Exception;
use ReflectionException;
use ReflectionClass;
use zap\traits\SingletonTrait;

class RuleFactory
{
    use SingletonTrait;

    private $instanceRules = [];

    private $rulesNamespaces = ['zap\\validator\\rules'];

    public function addNamespace($namespace){
        $this->rulesNamespaces[] = $namespace;
        return $this;
    }

    /**
     * @param $ruleName
     *
     * @return \zap\validator\AbstractRule
     * @throws \Exception
     */
    public function make($ruleName, $validator)
    {
        // 规则实例持有 $validator 引用，不能跨 Validator 复用，
        // 否则 Confirmed/Same/RequiredWith 会读取到上一次校验的数据源。
        foreach ($this->rulesNamespaces as $namespace) {
            try {
                $name = $namespace . '\\' . ucfirst(str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $ruleName))));
                return $this->createRule($name, ['validator' => $validator]);
            } catch (ReflectionException $exception) {
                continue;
            }
        }

        throw new Exception("Validator rule '{$ruleName}' not found in registered namespaces");
    }

    private function createRule($ruleName, $args = [])
    {
        $reflection = new ReflectionClass($ruleName);
        if (!$reflection->isSubclassOf(AbstractRule::class)) {
            throw new Exception("{$ruleName} must extends AbstructRule");
        }

        if (!$reflection->isInstantiable()) {
            throw new Exception(sprintf('"%s" must be instantiable', $ruleName));
        }

        return $reflection->newInstanceArgs($args);
    }



}