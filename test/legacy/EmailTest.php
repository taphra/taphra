<?php

use Taphra\Email;

class EmailTest extends \PHPUnit_Framework_TestCase {
  public function testCanSetConfig() {
    $email = new Email();
    $email->config('test');
    $this->assertSame('test', $email->config);
  }
  
  public function testtriggersAnErrorWhenNotSerialized() {
    /**
     * @TODO This test is crap. the processQueue() method should throw an
     * exception, not trigger an error. If it throws an exception, the test
     * can check for it instead of possibly passing the tests when an email is
     * somehow sent. "True" below is in reference to the response of trigger_error
     * in TaphraObject.
     */
    $email = new Email();
    $this->assertSame(true, $email->processQueue('iusgduig'));
  }
  
  public function testCanSetCharset() {
    $email = new Email();
    $email->charSet('test');
    $this->assertSame('test', $email->charSet);
  }
  
  public function testCanSetEncoding() {
    $email = new Email();
    $email->encoding('test');
    $this->assertSame('test', $email->encoding);
  }
  
  public function testCanAddToEmailAddresses() {
    $email = new Email();
    $email->to('test1@example.com');
    $email->to('test2@example.com');

    $expectedOutput = array(
        array('test1@example.com', ''),
        array('test2@example.com', ''),
    );
    $this->assertSame($expectedOutput, $email->to);
  }
  
  public function testCanClearToEmailAddresses() {
    $email = new Email();
    $email->to('test1@example.com');
    $email->to('test2@example.com');
    $email->clearTo();
    
    $this->assertSame(array(), $email->to);
  }
  
  public function testCanSetFrom() {
    $email = new Email();
    $email->from('test@example.com', 'Test Name');
    
    $this->assertSame('test@example.com', $email->from);
    $this->assertSame('Test Name', $email->fromName);
  }
  
  public function testCanSetSubject() {
    $email = new Email();
    $email->subject('test');
    
    $this->assertSame('test', $email->subject);
  }
  
  public function testCanSetText() {
    $email = new Email();
    
    $textVars = array(
        'var1'  => 'var value1',
        'var2'  => 'var value2',
    );
    
    $email->text('test', $textVars);
    
    $this->assertSame('content', $email->renderFrom);
    $this->assertSame('test', $email->text);
    $this->assertSame($textVars, $email->vars['text']);
  }
  
  public function testCanSetHtml() {
    $email = new Email();
    
    $htmlVars = array(
        'var1'  => 'var value1',
        'var2'  => 'var value2',
    );
    
    $email->html('test', $htmlVars);
    
    $this->assertSame('content', $email->renderFrom);
    $this->assertSame('test', $email->html);
    $this->assertSame($htmlVars, $email->vars['html']);
  }
  
  public function testCanSetTheme() {
    $email = new Email();
    $email->theme('test');
    
    $this->assertSame('test', $email->theme);
  }
  
  public function testCanSetTemplate() {
    $email = new Email();
    $email->format = 'html';
    
    $templateVars = array(
        'var1'  => 'var value1',
        'var2'  => 'var value2',
    );
    
    $email->template('test', $templateVars);
    
    $this->assertSame('template', $email->renderFrom);
    $this->assertSame('test', $email->template['html']);
    $this->assertSame($templateVars, $email->tplVars['html']);
  }
  
  public function testCanSetLayout() {
    $email = new Email();
    $email->format = 'html';
    $email->layout('test');
    
    $this->assertSame('test', $email->layout['html']);
  }
  
  public function testCanSetTextTemplate() {
    $email = new Email();
    
    $templateVars = array(
        'var1'  => 'var value1',
        'var2'  => 'var value2',
    );
    
    $email->textTemplate('test', $templateVars);
    
    $this->assertSame('text', $email->format);
    $this->assertSame('template', $email->renderFrom);
    $this->assertSame('test', $email->template['text']);
    $this->assertSame($templateVars, $email->tplVars['text']);
  }
  
  public function testCanSetHtmlTemplate() {
    $email = new Email();
    $email->format = 'text';
    
    $templateVars = array(
        'var1'  => 'var value1',
        'var2'  => 'var value2',
    );
    
    $email->htmlTemplate('test', $templateVars);
    
    $this->assertSame('both', $email->format);
    $this->assertSame('template', $email->renderFrom);
    $this->assertSame('test', $email->template['html']);
    $this->assertSame($templateVars, $email->tplVars['html']);
  }
  
  public function testCanSetTextLayout() {
    $email = new Email();
    $email->textLayout('test');
    $this->assertSame('test', $email->layout['text']);
  }
  
  public function testCanSetHtmlLayout() {
    $email = new Email();
    $email->htmlLayout('test');
    $this->assertSame('test', $email->layout['html']);
  }
  
  public function testCanSetTransportToMail() {
    $email = new Email();
    $email->transport('mail');
    
    $this->assertSame('mail', $email->mailer->Mailer);
  }
  
  public function testCanSetTransportToQmail() {
    $email = new Email();
    $email->transport('qmail');
    
    $this->assertSame('qmail', $email->mailer->Mailer);
  }
  
  public function testCanSetTransportToSendmail() {
    $email = new Email();
    $email->transport('sendmail');
    
    $this->assertSame('sendmail', $email->mailer->Mailer);
  }
  
  public function testWillThrowExceptionWhenSettingTransportToSmtpWithoutParams() {
    $email = new Email();
    
    try {
      $email->transport('smtp');
      $this->fail();
    } catch(TaphraException $e) {}
  }
  
  public function testWillThrowExceptionWhenSettingTransportToSmtpWithoutHost() {
    $email = new Email();
    
    $cm = new TestConfigManager();
    $smtpConfig = $cm->get('email.smtp');
    unset($smtpConfig['host']);
    
    try {
      $email->transport('smtp', $smtpConfig);
      $this->fail();
    } catch(TaphraException $e) {}
  }
  
  public function testCanSetTransportToSmtp() {
    $email = new Email();
    
    $cm = new TestConfigManager();
    $smtpConfig = $cm->get('email.smtp');
    $email->transport('smtp', $smtpConfig);
    
    $this->assertSame('smtp', $email->mailer->Mailer);
  }
  
  public function testCanAddAttachements() {
    $email = new Email();
    $email->attach('attach this', 'analyze that');
    
    $this->assertSame(array('analyze that' => 'attach this'), $email->attachments);
  }
  
  public function testCanClearAttachements() {
    $email = new Email();
    $email->attach('attach this', 'analyze that');
    $email->clearAttachments();
    
    $this->assertSame(array(), $email->attachments);
  }
  
  public function testCanAddCcEmailAddresses() {
    $email = new Email();
    $email->cc('test1@example.com');
    $email->cc('test2@example.com');

    $expectedOutput = array(
        array('test1@example.com', ''),
        array('test2@example.com', ''),
    );
    $this->assertSame($expectedOutput, $email->cc);
  }
  
  public function testCanClearCcEmailAddresses() {
    $email = new Email();
    $email->cc('test1@example.com');
    $email->cc('test2@example.com');
    $email->clearCc();
    
    $this->assertSame(array(), $email->cc);
  }
  
  public function testCanAddBccEmailAddresses() {
    $email = new Email();
    $email->bcc('test1@example.com');
    $email->bcc('test2@example.com');

    $expectedOutput = array(
        array('test1@example.com', ''),
        array('test2@example.com', ''),
    );
    $this->assertSame($expectedOutput, $email->bcc);
  }
  
  public function testCanClearBccEmailAddresses() {
    $email = new Email();
    $email->bcc('test1@example.com');
    $email->bcc('test2@example.com');
    $email->clearBcc();
    
    $this->assertSame(array(), $email->bcc);
  }
  
  public function testCanAddReplyToEmailAddresses() {
    $email = new Email();
    $email->replyTo('test1@example.com');
    $email->replyTo('test2@example.com');

    $expectedOutput = array(
        array('test1@example.com', ''),
        array('test2@example.com', ''),
    );
    $this->assertSame($expectedOutput, $email->replyTo);
  }
  
  public function testCanClearReplyToEmailAddresses() {
    $email = new Email();
    $email->bcc('test1@example.com');
    $email->bcc('test2@example.com');
    $email->clearReplyTo();
    
    $this->assertSame(array(), $email->replyTo);
  }
  
  public function testCanGetPhpMailerInstance() {
    $email = new Email();
    $this->assertInstanceOf('PHPMailer', $email->getMailer());
  }
  
  public function testCanSetKeepAlive() {
    $email = new Email();
    $email->keepAlive(true);
    
    $this->assertSame(true, $email->keepAlive);
  }
  
  public function testCanSetHeaders() {
    $email = new Email();
    $email->header('rubbish', 'crap');
    $email->header('brittish testes', 'bollocks');
    
    $expectedOutput = array(
        'rubbish' => 'crap',
        'brittish testes' => 'bollocks',
    );
    
    $this->assertSame($expectedOutput, $email->headers);
  }
}
