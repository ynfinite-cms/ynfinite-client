<?php
namespace App\Utils\Twig\Tokens;

#[\Twig\Attribute\YieldReady]
class IsCookieActiveNode extends \Twig\Node\Node {

    public $name;

    // $name: the cookie's alias; the check runs at render time (ConsentRuntime::cookieActive, Phase 10)
    public function __construct($tests, int $lineno, $name = null)
    {
        $nodes = ['tests' => $tests];
        $this->name = $name;

        parent::__construct($nodes, [], $lineno);
    }

    public function compile(\Twig\Compiler $compiler)
    {
        $compiler->addDebugInfo($this);
        $compiler->write('if (\\App\\Utils\\Twig\\ConsentRuntime::cookieActive(')->repr($this->name)->raw(")) {\n")->indent();
        $compiler->subcompile($this->getNode('tests'));
        $compiler->outdent()->write("}\n");
    }
}
