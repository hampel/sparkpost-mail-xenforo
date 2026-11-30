<?php namespace Tests\Feature;

use Tests\TestCase;

/**
 * The add-on's two admin controller extensions, dispatched through XenForo's router so each
 * controller's own access checks run.
 *
 * The visitor is a built administrator with user id 0. XenForo logs every non-GET admin request
 * to xf_admin_log, a real write, and skips the log for user id 0, so these requests write
 * nothing. The option save is a mocked repository for the same reason: the emailTransport
 * option belongs to the forum the suite runs against.
 */
class AdminControllersTest extends TestCase
{
	protected function actingAsOptionAdmin(): void
	{
		$admin = $this->actingAsMember(['is_admin' => true, 'user_id' => 0]);
		$this->setVisitorAdminPermissions($admin, ['option' => true]);
	}

	/**
	 * Core's setup step handles the transports it knows; this add-on intercepts "sparkpost" and
	 * answers with its own form. Without the interception core falls through to its default and
	 * the SparkPost choice leads nowhere.
	 */
	public function test_choosing_sparkpost_returns_the_sparkpost_form(): void
	{
		$this->actingAsOptionAdmin();

		$reply = $this->dispatch(
			'options/emailTransport/email-transport-setup',
			'admin',
			['new_type' => 'sparkpost'],
			[],
			'POST'
		);

		$this->assertReplyTemplate($reply, 'sparkpostmail_option_email_transport_sparkpost');
		$this->assertReplyParamSame($reply, 'type', 'sparkpost');
	}

	public function test_another_transport_is_left_to_core(): void
	{
		$this->actingAsOptionAdmin();

		$reply = $this->dispatch(
			'options/emailTransport/email-transport-setup',
			'admin',
			['new_type' => 'smtp'],
			[],
			'POST'
		);

		$this->assertReplyTemplate($reply, 'option_email_transport_server');
	}

	/**
	 * The form's values are written as keys inside core's own emailTransport option, which is
	 * where Option\EmailTransport reads them back from.
	 */
	public function test_saving_the_sparkpost_form_writes_the_transport_option(): void
	{
		$this->actingAsOptionAdmin();

		$this->mockRepository('XF:Option', function ($mock)
		{
			$mock->expects()->updateOption('emailTransport', [
				'emailTransport' => 'sparkpost',
				'apiKey' => 'a-key',
				'clickTracking' => true,
				'openTracking' => false,
				'testMode' => true,
			])->once();
		});

		$reply = $this->dispatch(
			'options/emailTransport/email-transport-sparkpost',
			'admin',
			[
				'emailTransport' => 'sparkpost',
				'apiKey' => 'a-key',
				'clickTracking' => '1',
				'testMode' => '1',
			],
			[],
			'POST'
		);

		$this->assertReplyIsRedirect($reply);
	}

	public function test_the_save_action_refuses_a_get(): void
	{
		$this->actingAsOptionAdmin();

		$this->assertReplyIsError($this->dispatch('options/emailTransport/email-transport-sparkpost', 'admin'), 405);
	}

	public function test_the_tools_test_page_shows_its_form(): void
	{
		$this->actingAsOptionAdmin();

		$reply = $this->dispatch('tools/test-sparkpostmail', 'admin');

		$this->assertReplyTemplate($reply, 'sparkpostmail_tools_test_sparkpost');
		$this->assertReplyParamSame($reply, 'results', false);
	}

	public function test_the_tools_test_page_refuses_an_admin_without_the_option_permission(): void
	{
		$admin = $this->actingAsMember(['is_admin' => true, 'user_id' => 0]);
		$this->setVisitorAdminPermissions($admin, []);

		$this->assertReplyIsError($this->dispatch('tools/test-sparkpostmail', 'admin'), 403);
	}
}
