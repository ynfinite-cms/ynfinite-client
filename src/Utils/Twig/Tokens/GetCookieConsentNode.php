<?php
namespace App\Utils\Twig\Tokens;

#[\Twig\Attribute\YieldReady]
class GetCookieConsentNode extends \Twig\Node\Node {

    public $twig;
    public $name;

    // $name: the cookie's alias. Decided at render time (ConsentRuntime::cookieConsent, Phase 10): with consent the
    // block's content, without it the consent template with that cookie, as before (then decided at compile time)
    public function __construct($tests, int $lineno, $twig, $name = null)
    {
        $nodes = ['tests' => $tests];
        $this->twig = $twig;
        $this->name = $name;

        parent::__construct($nodes, [], $lineno);
    }

    public function compile(\Twig\Compiler $compiler): void
    {
        $compiler->addDebugInfo($this);
        $consent = '$' . $compiler->getVarName();
        $compiler->write($consent . ' = \\App\\Utils\\Twig\\ConsentRuntime::cookieConsent(')->repr($this->name)->raw(");\n");
        $compiler->write('if (' . $consent . "['active']) {\n")->indent();
        $compiler->subcompile($this->getNode('tests'));
        $compiler->outdent()->write("} else {\n")->indent();
        $compiler->write('yield from $this->load(\'yn/module/consentManager/consent.twig\', ');
        $compiler->repr($this->getTemplateLine());
        $compiler->raw(')->unwrap()->yield(array("cookie" => ' . $consent . "['cookie']));\n");
        $compiler->outdent()->write("}\n");
    }
}
