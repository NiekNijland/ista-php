<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Tests\Unit\Support;

use NiekNijland\Ista\Support\HtmlFormParser;
use NiekNijland\Ista\Tests\LoginResponses;
use PHPUnit\Framework\TestCase;

class HtmlFormParserTest extends TestCase
{
    public function test_live_keycloak_form_is_parsed(): void
    {
        $forms = HtmlFormParser::forms(LoginResponses::fixture('keycloak-login-form.html'));

        $this->assertCount(1, $forms);
        $this->assertSame('kc-form-login', $forms[0]->id());
        $this->assertStringStartsWith('https://login.ista.com/realms/portal_nl/login-actions/authenticate?session_code=SESSION-CODE-PLACEHOLDER&execution=', (string) $forms[0]->action());
        $this->assertTrue($forms[0]->hasInputNamed('username'));
        $this->assertTrue($forms[0]->hasInputNamed('password'));
        $this->assertSame(['credentialId' => ''], $forms[0]->hiddenFields());
    }

    public function test_html_inside_comments_is_ignored(): void
    {
        $forms = HtmlFormParser::forms('<!-- <form id="old" action="/evil"></form> --><form id="real" action="/ok"></form>');

        $this->assertCount(1, $forms);
        $this->assertSame('real', $forms[0]->id());
    }

    public function test_attribute_order_quoting_case_and_entities_do_not_matter(): void
    {
        $forms = HtmlFormParser::forms("<FORM METHOD=post ACTION='/a?x=1&amp;y=2'><INPUT VALUE=\"a &amp; b\" NAME='n' TYPE=hidden><input type=hidden name=bare value=plain></FORM>");

        $this->assertSame('/a?x=1&y=2', $forms[0]->action());
        $this->assertSame(['n' => 'a & b', 'bare' => 'plain'], $forms[0]->hiddenFields());
    }

    public function test_form_without_action_reports_null_and_no_forms_yields_empty_list(): void
    {
        $this->assertNull(HtmlFormParser::forms('<form></form>')[0]->action());
        $this->assertSame([], HtmlFormParser::forms('<p>nothing</p>'));
        $this->assertNull(HtmlFormParser::forms('<form></form>')[0]->id());
    }

    public function test_input_by_id_or_name_and_boolean_attributes(): void
    {
        $input = HtmlFormParser::inputByIdOrName('<input type="checkbox" id="SwitchMFA" checked>', 'SwitchMFA');

        $this->assertNotNull($input);
        $this->assertArrayHasKey('checked', $input);
        $this->assertNull(HtmlFormParser::inputByIdOrName('<input id="x">', 'y'));
        $this->assertSame('1', HtmlFormParser::inputByIdOrName('<input name="__twj_" value="1">', '__twj_')['value'] ?? null);
    }

    public function test_meta_content(): void
    {
        $this->assertSame('tok', HtmlFormParser::metaContent('<meta name="viewport" content="x"><meta content="tok" name="csrf-token" />', 'csrf-token'));
        $this->assertNull(HtmlFormParser::metaContent('<meta name="viewport" content="x">', 'csrf-token'));
        $this->assertNull(HtmlFormParser::metaContent('<p>nothing</p>', 'csrf-token'));
    }

    public function test_select_options(): void
    {
        $options = HtmlFormParser::selectOptions('<select name="c"><option value="a" selected>A &amp; B</option><option value="b">B<option>plain</select>', 'c');

        $this->assertSame([
            ['value' => 'a', 'label' => 'A & B', 'selected' => true],
            ['value' => 'b', 'label' => 'B', 'selected' => false],
            ['value' => 'plain', 'label' => 'plain', 'selected' => false],
        ], $options);
        $this->assertSame([], HtmlFormParser::selectOptions('<select id="other"><option>x</select>', 'c'));
        $this->assertSame([], HtmlFormParser::selectOptions('<p></p>', 'c'));
    }
}
