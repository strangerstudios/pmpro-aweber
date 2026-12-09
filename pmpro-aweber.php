<?php
/*
Plugin Name: Paid Memberships Pro - AWeber Add On
Plugin URI: https://www.paidmembershipspro.com/add-ons/pmpro-aweber-integration/
Description: Add users and members to AWeber lists based on their membership level.
Version: 1.4.3
Author: Paid Memberships Pro
Author URI: https://www.paidmembershipspro.com/
Text Domain: pmpro-aweber
Domain Path: /languages
*/
/*
	Copyright 2011	Stranger Studios	(email : jason@strangerstudios.com)
	GPLv2 Full license details in license.txt
*/

/*
	These keys are for the PMPro-AWeber App.
	Your user keys should be entered on the settings page at Settings --> PMPro AWeber in your WP dashboard.
*/
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define('PMPROAW_APPID', '7f549046');

// Load deprecated.php
require_once( dirname( __FILE__ ) . '/includes/deprecated.php' );

//load text domain
function pmproaw_load_textdomain() {
	load_plugin_textdomain( 'pmpro-aweber', false, basename( dirname( __FILE__ ) ) . '/languages' );
}
add_action( 'plugins_loaded', 'pmproaw_load_textdomain' );

//init
function pmproaw_init()
{
	//include AWeberAPI Class if we don't have it already
	if(!class_exists("AWeberAPI"))
	{
		require_once(dirname(__FILE__) . "/includes/aweber_api/aweber_api.php");
	}
	
	//get options for below
	$options = get_option("pmproaw_options");
	
	//default new unsubscribe option to 'Yes (Only old lists.)'
	if(empty($options)) {
		$options = array('unsubscribe'=>'1');
		update_option('pmproaw_options', $options);
	} elseif(!isset($options['unsubscribe'])) {
		$options['unsubscribe'] = 1;
		update_option('pmproaw_options', $options);
	}
	
	//setup hooks for new users	
	if(!empty($options['users_lists']))
		add_action("user_register", "pmproaw_user_register");
}
add_action("init", "pmproaw_init", 30);

/*
	Load the AWeber API
*/
function pmproaw_getAccount($force = false)
{
	global $pmproaw_aweber_api, $pmproaw_aweber_account;	
	
	// Ensure that the API library has been loaded
	pmproaw_init();
	
	if(empty($force) && empty($pmproaw_aweber_account)) {		
		$options = get_option("pmproaw_options");
		
		if(empty($options['consumer_key']) || empty($options['consumer_secret']) || empty($options['access_key']) || empty($options['access_secret']))
			return false;
		
		try {
			$pmproaw_aweber_api = new AWeberAPI($options['consumer_key'], $options['consumer_secret']);
			$pmproaw_aweber_account = $pmproaw_aweber_api->getAccount($options['access_key'], $options['access_secret']);
		} catch(AWeberAPIException $exc) {			
			global $pmproaw_exception;
			$pmproaw_exception = $exc;				
			
			return false;
		}
	}
	
	return $pmproaw_aweber_account;
}

//if the API is not working, show a notice and link to settings
function pmproaw_admin_notices() {
	//check transient so we don't check to often
	$pmproaw_api_squelch_notice = get_transient('pmproaw_api_squelch_notice');
	if($pmproaw_api_squelch_notice)
		return;
	
	//don't show on the options page
	if(!empty($_REQUEST['page']) && $_REQUEST['page'] == 'pmproaw_options') // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check of the current admin page.
		return;
		
	//haven't checked in a while so try to connect
	$account = pmproaw_getAccount();
	if(empty($account)) {
	?>
	<div class="notice notice-error is-dismissible">
		<p><?php esc_html_e( 'Error connecting to the AWeber API.', 'pmpro-aweber' ); ?> <a href="<?php echo esc_url( admin_url('options-general.php?page=pmproaw_options') );?>"><?php esc_html_e( 'Please check your PMPro AWeber settings and reauthorize if necessary.', 'pmpro-aweber' ); ?></a></p>
	</div>
	<?php
	} else {
		//API seems okay, let's disable the check for 24 hours
		set_transient('pmproaw_api_squelch_notice', true, 60*60*24);
	}
}
add_action('admin_notices', 'pmproaw_admin_notices');

//subscribe users when they register
//runs at checkout too: PMPro creates the user before payment, so failed checkouts stay on the non-member lists
function pmproaw_user_register($user_id)
{
	clean_user_cache($user_id);
	
	$options = get_option("pmproaw_options");
	
	//should we add them to any lists?
	if(!empty($options['users_lists']) && !empty($options['access_key']) && !empty($options['access_secret']))
	{
		//get user info
		$list_user = get_userdata($user_id);
		
		//subscribe to each list
		foreach($options['users_lists'] as $list_id)
		{
			try {
				pmproaw_subscribe($list_id, $list_user);
			}
			catch(AWeberAPIException $exc) {
				//just catching errors so users don't see them
			}
		}
	}
}

/**
 * Handle list changes after membership levels are changed.
 *
 * @since 1.3.4
 *
 * @param array $old_user_levels Array with user ID as key and array of old levels as value.
 */
function pmproaw_pmpro_after_all_membership_level_changes( $old_user_levels ) {
	// Get options.
	$options = get_option( 'pmproaw_options' );

	// Loop through all the users who have had changes.
	foreach ( $old_user_levels as $user_id => $old_levels ) {
		// Get the lists that the user should now be subscribed to.
		$new_lists = array();
		$levels = pmpro_getMembershipLevelsForUser( $user_id );
		if ( empty( $levels ) ) {
			// User does not have a memberhsip level. Get non-member lists.
			if ( ! empty( $options['users_lists'] ) ) {
				$new_lists = $options['users_lists'];
			}
		} else {
			foreach ( $levels as $level ) {
				if ( ! empty( $options['level_' . $level->id . '_lists'] ) ) {
					$new_lists = array_merge( $new_lists, $options['level_' . $level->id . '_lists'] );
				}
			}
		}

		// Get the lists that the user used to be subscribed to if we are going to unsubscribe.
		$old_lists = array();
		if ( ! empty( $options['unsubscribe'] ) ) {
			// Get the lists that the user was subscribed to before the change.
			$old_lists = array();
			if ( empty( $old_levels ) ) {
				// User did not have a membership level before. Get non-member lists.
				if ( ! empty( $options['users_lists'] ) ) {
					$old_lists = $options['users_lists'];
				}
			} else {
				foreach ( $old_levels as $level ) {
					if ( ! empty( $options['level_' . $level->id . '_lists'] ) ) {
						$old_lists = array_merge( $old_lists, $options['level_' . $level->id . '_lists'] );
					}
				}
			}
		}

		// Unique both sets of lists.
		$new_lists = array_unique( $new_lists );
		$old_lists = array_unique( $old_lists );

		// Calculate the unsubscribe lists.
		$unsubscribe_lists = array_diff( $old_lists, $new_lists );

		// Process all subscriptions.
		$user = get_userdata( $user_id );
		foreach ( $new_lists as $list_id ) {
			// Subscribe the user to the list.
			try {
				pmproaw_subscribe( $list_id, $user );
			} catch ( AWeberAPIException $exc ) {
				// Just catching errors so users don't see them.
			}
		}

		// Process all unsubscriptions.
		foreach ( $unsubscribe_lists as $list_id ) {
			// Unsubscribe the user from the list.
			try {
				pmproaw_unsubscribe( $list_id, $user );
			} catch ( AWeberAPIException $exc ) {
				// Just catching errors so users don't see them.
			}
		}
	}
}
add_action( 'pmpro_after_all_membership_level_changes', 'pmproaw_pmpro_after_all_membership_level_changes' );

function pmproaw_unsubscribe($list_id, $list_user)
{	
	//accept arrays as well
	if(is_array($list_id))
		$list_id = $list_id['id'];
	
	//get aweber account or fail
	$account = pmproaw_getAccount();	
	if(empty($account))
		return;
	
	//get list
	$listURL = "/accounts/{$account->id}/lists/{$list_id}";
	$aw_list = $account->loadFromUrl($listURL);

	//find subscriber
	$subscribers = $aw_list->subscribers;							
	$params = array('email' => $list_user->user_email);
	$found_subscribers = $subscribers->find($params);
												
	//unsubscribe
	foreach($found_subscribers as $subscriber)
	{							
		$subscriber->status = 'unsubscribed';
		$subscriber->save();							
	}
}

function pmproaw_subscribe($list_id, $list_user)
{
	//accept arrays as well
	if(is_array($list_id))
		$list_id = $list_id['id'];
	
	//get aweber account or fail
	$account = pmproaw_getAccount();	
	if(empty($account))
		return;
	
	$listURL = "/accounts/{$account->id}/lists/{$list_id}";
	$list = $account->loadFromUrl($listURL);
	$subscribers = $list->subscribers;
	if (!$custom_fields = apply_filters("pmpro_aweber_custom_fields", array(), $list_user))
	{
		$new_subscriber = $subscribers->create(array(
				'email' => $list_user->user_email,
				'name' => trim($list_user->first_name . " " . $list_user->last_name),
		                'update_existing' => 'true',
				'status' => 'subscribed',
		));
	}
	
	else
	{
		$new_subscriber = $subscribers->create(array(
				'email' => $list_user->user_email,
				'name' => trim($list_user->first_name . " " . $list_user->last_name),
                                'update_existing' => 'true',
                                'status' => 'subscribed',
                                'custom_fields' => $custom_fields,
		));
	}
}

//change email in AWeber if a user's email is changed in WordPress
function pmproaw_profile_update($user_id, $old_user_data)
{
	//get aweber account or fail
	$account = pmproaw_getAccount();	
	if(empty($account))
		return;
	
	$new_user_data = get_userdata($user_id);
	if($new_user_data->user_email != $old_user_data->user_email)
	{			
		try {
			//get all lists
			if($account->lists->data['total_size'] > 99) {
				//need to grab lists this way to get > 100
				$pmproaw_lists = array();
				foreach($account->lists as $somelist) {
					$pmproaw_lists[] = $somelist->data;
				}
			} else {
				//just get the entries array which has first 100
				$pmproaw_lists = $account->lists->data['entries'];
			}

			if(!empty($pmproaw_lists))
			{
				foreach($pmproaw_lists as $list)
				{
					// Catch errors per list so one failing list doesn't stop the rest from updating.
					try {
						//get list
						$listURL = "/accounts/{$account->id}/lists/{$list['id']}";
						$aw_list = $account->loadFromUrl($listURL);

						//find subscriber
						$subscribers = $aw_list->subscribers;
					
						$params = array(
							'status' => 'subscribed',
							'email'  => $old_user_data->user_email,
						);
						$found_subscribers = $subscribers->find($params);
						if ( count( $found_subscribers ) ) {
							// Subscriber found. Change email.
							$subscriber = $found_subscribers[0];
							$subscriber->email = $new_user_data->user_email;
							$subscriber->save();
						}
					}
					catch(AWeberAPIException $exc) {
						//just catching errors to hide them from users
					}
				}
			}
		}
		catch(AWeberAPIException $exc) {
			//just catching errors to hide them from users
		}
	}
}
add_action("profile_update", "pmproaw_profile_update", 10, 2);

//admin init. registers settings
function pmproaw_admin_init()
{
	// setup settings
	register_setting('pmproaw_options', 'pmproaw_options', 'pmproaw_options_validate');	
	add_settings_section('pmproaw_section_general', esc_html__( 'General Settings', 'pmpro-aweber' ), 'pmproaw_section_general', 'pmproaw_options');		
	add_settings_field('pmproaw_option_authorization_code', esc_html__( 'AWeber Authorization Code', 'pmpro-aweber' ), 'pmproaw_option_authorization_code', 'pmproaw_options', 'pmproaw_section_general');		
	add_settings_field('pmproaw_option_consumer_key', esc_html__( 'AWeber Consumer Key', 'pmpro-aweber' ), 'pmproaw_option_consumer_key', 'pmproaw_options', 'pmproaw_section_general');		
	add_settings_field('pmproaw_option_consumer_secret', esc_html__( 'AWeber Consumer Secret', 'pmpro-aweber' ), 'pmproaw_option_consumer_secret', 'pmproaw_options', 'pmproaw_section_general');		
	add_settings_field('pmproaw_option_access_key', esc_html__( 'AWeber Access Key', 'pmpro-aweber' ), 'pmproaw_option_access_key', 'pmproaw_options', 'pmproaw_section_general');		
	add_settings_field('pmproaw_option_access_secret', esc_html__( 'AWeber Access Secret', 'pmpro-aweber' ), 'pmproaw_option_access_secret', 'pmproaw_options', 'pmproaw_section_general');		
	add_settings_field('pmproaw_option_users_lists', esc_html__( 'Non-Members Lists', 'pmpro-aweber' ), 'pmproaw_option_users_lists', 'pmproaw_options', 'pmproaw_section_general');	
	// add_settings_field('pmproaw_option_double_opt_in', 'Require Double Opt-in?', 'pmproaw_option_double_opt_in', 'pmproaw_options', 'pmproaw_section_general');	
	add_settings_field('pmproaw_option_unsubscribe', esc_html__( 'Unsubscribe on Level Change?', 'pmpro-aweber' ), 'pmproaw_option_unsubscribe', 'pmproaw_options', 'pmproaw_section_general');	

	// pmpro-related options	
	add_settings_section('pmproaw_section_levels', esc_html__( 'Membership Levels and Lists', 'pmpro-aweber' ), 'pmproaw_section_levels', 'pmproaw_options');
	
	//add options for levels	
	$pmproaw_levels = pmproaw_getPMProLevels();
	if(!empty($pmproaw_levels))
	{						
		foreach($pmproaw_levels as $level)
		{
			add_settings_field('pmproaw_option_memberships_lists_' . $level->id, $level->name, 'pmproaw_option_memberships_lists', 'pmproaw_options', 'pmproaw_section_levels', array($level));
		}
	}
}
add_action("admin_init", "pmproaw_admin_init");

/**
 * Get all PMPro levels, including hidden levels.
 * The pmpro_getAllLevels function is good enough to use now.
 * But PMPro might not be installed, so we need this wrapper.
 */
function pmproaw_getPMProLevels()
{	
	if ( function_exists( 'pmpro_getAllLevels' ) ) {
		$pmproaw_levels = pmpro_getAllLevels( true, true );
	} else {
		$pmproaw_levels = array();
	}
	
	return $pmproaw_levels;
}

//options sections
function pmproaw_section_general()
{	
?>
<p></p>	
<?php
}

//options sections
function pmproaw_section_levels()
{	
	global $wpdb;
	
	$pmproaw_levels = pmproaw_getPMProLevels();
	
	//do we have PMPro installed?
	if(class_exists("MemberOrder"))
	{
	?>
		<p><?php esc_html_e( 'PMPro is installed.', 'pmpro-aweber' ); ?></p>
	<?php
		//do we have levels?
		if(empty($pmproaw_levels))
		{
		?>
		<p><?php
			printf(
				/* translators: %s: link to the Membership Levels page */
				esc_html__( 'Once you\'ve %s, you will be able to assign AWeber lists to them here.', 'pmpro-aweber' ),
				'<a href="admin.php?page=pmpro-membershiplevels">' . esc_html__( 'created some levels in Paid Memberships Pro', 'pmpro-aweber' ) . '</a>'
			);
		?></p>
		<?php
		}
		else
		{
		?>
		<p><?php esc_html_e( 'For each level below, choose the lists which should be subscribed to when a new user registers.', 'pmpro-aweber' ); ?></p>
		<?php
		}
	}
	else
	{
		//just deactivated or needs to be installed?
		if(file_exists(dirname(__FILE__) . "/../paid-memberships-pro/paid-memberships-pro.php"))
		{
			//just deactivated
			?>
			<p><?php
				printf(
					/* translators: %s: link to activate Paid Memberships Pro */
					esc_html__( '%s to add membership functionality to your site and finer control over your AWeber lists.', 'pmpro-aweber' ),
					'<a href="plugins.php?plugin_status=inactive">' . esc_html__( 'Activate Paid Memberships Pro', 'pmpro-aweber' ) . '</a>'
				);
			?></p>
			<?php
		}
		else
		{
			//needs to be installed
			?>
			<p><?php
				printf(
					/* translators: %s: link to install Paid Memberships Pro */
					esc_html__( '%s to add membership functionality to your site and finer control over your AWeber lists.', 'pmpro-aweber' ),
					'<a href="plugin-install.php?tab=search&type=term&s=paid+memberships+pro&plugin-search-input=Search+Plugins">' . esc_html__( 'Install Paid Memberships Pro', 'pmpro-aweber' ) . '</a>'
				);
			?></p>
			<?php
		}
	}
}


//options code
function pmproaw_option_authorization_code()
{
	global $pmproaw_exception;
	
	$options = get_option('pmproaw_options');		
	if(isset($options['authorization_code']))
		$authorization_code = $options['authorization_code'];
	else
		$authorization_code = "";
	
	echo "<textarea name='pmproaw_options[authorization_code]' cols='60' rows='3'>" . esc_textarea($authorization_code) . "</textarea>";	
	
	if(empty($authorization_code)){
		echo "<div class='updated inline'><p>" . esc_html__( 'To get started, you must authorize this website to access your AWeber account.', 'pmpro-aweber' ) . "<br /><a target='_blank' href='?page=pmproaw_options&oauth=1'>" . esc_html__( 'Click here to authorize this site to access your AWeber account.', 'pmpro-aweber' ) . "</a><br />" . esc_html__( "Then copy the 'authorization code' given into the field above and click 'Save Settings' to continue.", 'pmpro-aweber' ) . "</p></div>";
	} elseif(!empty($pmproaw_exception)) {
		echo "<div class='notice notice-error inline'><p>" . esc_html__( 'You must reauthorize the PMPro AWeber App at AWeber.', 'pmpro-aweber' ) . "<br /><a target='_blank' href='?page=pmproaw_options&oauth=1'>" . esc_html__( 'Click here to authorize this site to access your AWeber account.', 'pmpro-aweber' ) . "</a><br />" . esc_html__( "Then copy the new 'authorization code' given and replace it into the field above and click 'Save Settings' to continue.", 'pmpro-aweber' ) . "</p></div>";
	}
	
	//show an extra save settings button sometimes
	if(empty($authorization_code) || !empty($pmproaw_exception)) {
	?>
	<input type="submit" name="submit" class="button-primary" value="<?php esc_attr_e( 'Save Settings', 'pmpro-aweber' ); ?>">
	<?php
	}
}

function pmproaw_option_consumer_key()
{
	$options = get_option('pmproaw_options');		
	if(isset($options['consumer_key']))
		$consumer_key = $options['consumer_key'];
	else
		$consumer_key = "";
	
	?>
	<input id='pmproaw_consumer_key' name='pmproaw_options[consumer_key]' size='80' type='text' value='<?php echo esc_attr($consumer_key); ?>' readonly='readonly'/>
	<br /><small><?php esc_html_e( 'This value is automatically generated when the Authorization Code above is set.', 'pmpro-aweber' ); ?></small>
	<script>
		//hide this row in the table
		jQuery('#pmproaw_consumer_key').closest('tr').hide();
	</script>
	<?php
}

function pmproaw_option_consumer_secret()
{
	$options = get_option('pmproaw_options');		
	if(isset($options['consumer_secret']))
		$consumer_secret = $options['consumer_secret'];
	else
		$consumer_secret = "";
	
	?>
	<input id='pmproaw_consumer_secret' name='pmproaw_options[consumer_secret]' size='80' type='text' value='<?php echo esc_attr($consumer_secret); ?>' readonly='readonly'/>
	<br /><small><?php esc_html_e( 'This value is automatically generated when the Authorization Code above is set.', 'pmpro-aweber' ); ?></small>
	<script>
		//hide this row in the table
		jQuery('#pmproaw_consumer_secret').closest('tr').hide();
	</script>
	<?php
}

function pmproaw_option_access_key()
{
	$options = get_option('pmproaw_options');		
	if(isset($options['access_key']))
		$access_key = $options['access_key'];
	else
		$access_key = "";
	
	?>
	<input id='pmproaw_access_key' name='pmproaw_options[access_key]' size='80' type='text' value='<?php echo esc_attr($access_key); ?>' readonly='readonly'/>
	<br /><small><?php esc_html_e( 'This value is automatically generated when the Authorization Code above is set.', 'pmpro-aweber' ); ?></small>
	<script>
		//hide this row in the table
		jQuery('#pmproaw_access_key').closest('tr').hide();
	</script>
	<?php
}

function pmproaw_option_access_secret()
{
	$options = get_option('pmproaw_options');		
	if(isset($options['access_secret']))
		$access_secret = $options['access_secret'];
	else
		$access_secret = "";
	
	?>
	<input id='pmproaw_access_secret' name='pmproaw_options[access_secret]' size='80' type='text' value='<?php echo esc_attr($access_secret); ?>' readonly='readonly'/>
	<br /><small><?php esc_html_e( 'This value is automatically generated when the Authorization Code above is set.', 'pmpro-aweber' ); ?></small>
	<script>
		//hide this row in the table
		jQuery('#pmproaw_access_secret').closest('tr').hide();
	</script>
	<?php
}

function pmproaw_option_users_lists()
{	
	global $pmproaw_lists;
	$options = get_option('pmproaw_options');
		
	if(isset($options['users_lists']) && is_array($options['users_lists']))
		$selected_lists = $options['users_lists'];
	else
		$selected_lists = array();
	
	if(!empty($pmproaw_lists))
	{
		echo "<select multiple='yes' name=\"pmproaw_options[users_lists][]\">";
		foreach($pmproaw_lists as $list)
		{
			echo "<option value='" . esc_attr( $list['id'] ) . "' ";
			if(in_array($list['id'], $selected_lists))
				echo "selected='selected'";
			echo ">" . esc_html( $list['name'] ) . "</option>";
		}
		echo "</select>";
	}
	else
	{
		esc_html_e( 'No lists found.', 'pmpro-aweber' );
	}	
}

function pmproaw_option_double_opt_in()
{
	$options = get_option('pmproaw_options');	
	?>
	<select name="pmproaw_options[double_opt_in]">
		<option value="0" <?php selected($options['double_opt_in'], 0);?>><?php esc_html_e( 'No', 'pmpro-aweber' ); ?></option>
		<option value="1" <?php selected($options['double_opt_in'], 1);?>><?php esc_html_e( 'Yes', 'pmpro-aweber' ); ?></option>		
	</select>
	<?php
}

function pmproaw_option_memberships_lists($level)
{	
	global $pmproaw_lists;
	$options = get_option('pmproaw_options');
	
	$level = $level[0];	//WP stores this in the first element of an array
		
	if(isset($options['level_' . $level->id . '_lists']) && is_array($options['level_' . $level->id . '_lists']))
		$selected_lists = $options['level_' . $level->id . '_lists'];
	else
		$selected_lists = array();
	
	if(!empty($pmproaw_lists))
	{
		echo "<select multiple='yes' name=\"pmproaw_options[level_" . esc_attr( $level->id ) . "_lists][]\">";
		foreach($pmproaw_lists as $list)
		{
			echo "<option value='" . esc_attr( $list['id'] ) . "' ";
			if(in_array($list['id'], $selected_lists))
				echo "selected='selected'";
			echo ">" . esc_html( $list['name'] ) . "</option>";
		}
		echo "</select>";
	}
	else
	{
		esc_html_e( 'No lists found.', 'pmpro-aweber' );
	}	
}

// validate our options
function pmproaw_options_validate($input) 
{					
	$pmproaw_levels = pmproaw_getPMProLevels();
	$options = get_option('pmproaw_options');
	
	//api key
	$newinput['authorization_code'] = trim(preg_replace("[^a-zA-Z0-9\-\|]", "", $input['authorization_code']));
	$newinput['consumer_key'] = trim(preg_replace("[^a-zA-Z0-9\-]", "", $input['consumer_key']));
	$newinput['consumer_secret'] = trim(preg_replace("[^a-zA-Z0-9\-]", "", $input['consumer_secret']));
	$newinput['access_key'] = trim(preg_replace("[^a-zA-Z0-9\-]", "", $input['access_key']));
	$newinput['access_secret'] = trim(preg_replace("[^a-zA-Z0-9\-]", "", $input['access_secret']));

	//clear access key and secret if authorization code was updated
	$old_authorization_code = isset( $options['authorization_code'] ) ? $options['authorization_code'] : '';
	if($old_authorization_code != $newinput['authorization_code']) {		
		$newinput['consumer_key'] = '';
		$newinput['consumer_secret'] = '';
		$newinput['access_key'] = '';
		$newinput['access_secret'] = '';

		$reauthorizing = true;
	} else {
		$reauthorizing = false;
	}
	
	//other settings
	//$newinput['double_opt_in'] = intval($input['double_opt_in']);	
	$newinput['unsubscribe'] = preg_replace("[^a-zA-Z0-9\-]", "", $input['unsubscribe']);

	//user lists	
	if( $reauthorizing ) {
		//no lists, probably needs to authenticate, keep old settings
		if ( isset( $options['users_lists'] ) ) {
			$newinput['users_lists'] = $options['users_lists'];
		}
	} else {
		//grab data from input
		if(!empty($input['users_lists']) && is_array($input['users_lists']))
		{
			$count = count($input['users_lists']);
			for($i = 0; $i < $count; $i++)
				$newinput['users_lists'][] = trim(preg_replace("[^a-zA-Z0-9\-]", "", $input['users_lists'][$i]));
		}
	}
	
	//membership lists	
	if(!empty($pmproaw_levels)) {
		foreach($pmproaw_levels as $level) {
			if( $reauthorizing ) {
				//no lists, probably needs to authenticate, keep old settings
				if ( isset( $options['level_' . $level->id . '_lists'] ) ) {
					$newinput['level_' . $level->id . '_lists'] = $options['level_' . $level->id . '_lists'];
				}
			} else {
				//grab data from input
				if(!empty($input['level_' . $level->id . '_lists']) && is_array($input['level_' . $level->id . '_lists'])) {
					$count = count($input['level_' . $level->id . '_lists']);
					for($i = 0; $i < $count; $i++)
						$newinput['level_' . $level->id . '_lists'][] = trim(preg_replace("[^a-zA-Z0-9\-]", "", $input['level_' . $level->id . '_lists'][$i]));
				}
			}
		}
	}
	
	return $newinput;
}		

// add the admin options page	
function pmproaw_admin_add_page() 
{
	add_options_page( esc_html__( 'PMPro AWeber Options', 'pmpro-aweber' ), esc_html__( 'PMPro AWeber', 'pmpro-aweber' ), 'manage_options', 'pmproaw_options', 'pmproaw_options_page');
}
add_action('admin_menu', 'pmproaw_admin_add_page');

//oauth
function pmproaw_init_oauth()
{	
	if(is_admin())
	{
		if(!empty($_REQUEST['page']) && $_REQUEST['page'] == "pmproaw_options" && !empty($_REQUEST['oauth'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect to the fixed AWeber authorization URL; no state change.
		{
			// Redirect your user to the distributed app authorization URL
			$authorizationURL = "https://auth.aweber.com/1.0/oauth/authorize_app/" . PMPROAW_APPID;
			header("Location: $authorizationURL");
			exit();
		}
	}
}
add_action("init", "pmproaw_init_oauth");

//show exception error
function pmproaw_printAWeberAPIException($exc) {
	//don't print unless we're on the settings page
	if(!current_user_can('manage_options') || (is_admin() && !empty($_REQUEST['page']) && $_REQUEST['page'] != 'pmproaw_options')) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check of the current admin page.
		return;
	
	print "<div class='notice notice-error'><h3>AWeberAPIException:</h3>";
	print " <li> Type: " . esc_html( $exc->type ) . "              <br>";
	print " <li> Msg : " . esc_html( $exc->message ) . "           <br>";
	print " <li> Docs: " . esc_html( $exc->documentation_url ) . " <br>";
	print "</div>";
}

//html for options page
function pmproaw_options_page()
{
	global $pmproaw_lists;
	
	//check for a valid API key and get lists
	$options = get_option("pmproaw_options");	
	
	//get token if needed
	if(!empty($options['authorization_code']) && (empty($options['consumer_key']) || empty($options['consumer_secret']) || empty($options['access_key']) || empty($options['access_secret'])))
	{
		try {
			# set $authorization_code to the code that is given to you from
			# https://auth.aweber.com/1.0/oauth/authorize_app/YOUR_APP_ID			
			$auth = AWeberAPI::getDataFromAweberID($options['authorization_code']);			
			list($consumerKey, $consumerSecret, $accessKey, $accessSecret) = $auth;

			# Store the Consumer key/secret, as well as the AccessToken key/secret
			# in your app, these are the credentials you need to access the API.
			$options['consumer_key'] = $consumerKey;
			$options['consumer_secret'] = $consumerSecret;
			$options['access_key'] = $accessKey;
			$options['access_secret'] = $accessSecret;
			
			update_option('pmproaw_options', $options);			
		}
		catch(AWeberAPIException $exc) {
			global $pmproaw_exception;
			$pmproaw_exception = $exc;	
			pmproaw_printAWeberAPIException($exc);			
		}
	}
	
	//get lists
	if(!empty($options['consumer_key']) && !empty($options['consumer_secret']) && !empty($options['access_key']) && !empty($options['access_secret']))
	{
		//get aweber account or fail
		$account = pmproaw_getAccount();	
		if(!empty($account)) {
			try {								
				if($account->lists->data['total_size'] > 99) {
					//need to grab lists this way to get > 100
					$pmproaw_lists = array();					
					foreach($account->lists as $somelist) {
						$pmproaw_lists[] = $somelist->data;
					}
				} else {
					//just get the entries array which has first 100
					$pmproaw_lists = $account->lists->data['entries'];
				}
				
				$all_lists = array();
								
				//save all lists in an option
				$i = 0;	
				foreach ( $pmproaw_lists as $list ) {
					$all_lists[$i]['id'] = $list['id'];				
					$all_lists[$i]['account_id'] = $account->id;
					$all_lists[$i]['name'] = $list['name'];
					$i++;
				}
				
				/** Save all of our new data */
				update_option( "pmproaw_all_lists", $all_lists);
				
			} catch(AWeberAPIException $exc) {
				global $pmproaw_exception;
				$pmproaw_exception = $exc;
				pmproaw_printAWeberAPIException($exc);
			}
		} else {
			global $pmproaw_exception;
			if(!empty($pmproaw_exception)) {
				pmproaw_printAWeberAPIException($pmproaw_exception);
			}			
		}
	}
?>
<div class="wrap">
	<div id="icon-options-general" class="icon32"><br></div>
	<h2><?php esc_html_e( 'PMPro AWeber Integration Options', 'pmpro-aweber' ); ?></h2>		
	
	<?php if(!empty($msg)) { ?>
		<div class="message <?php echo esc_attr( $msgt ); ?>"><p><?php echo esc_html( $msg ); ?></p></div>
	<?php } ?>
	
	<form action="options.php" method="post">
		
		<p><?php esc_html_e( 'This plugin will integrate your site with AWeber. You can choose one or more AWeber lists to have users subscribed to when they signup for your site.', 'pmpro-aweber' ); ?></p>
		<p><?php
			printf(
				/* translators: %s: link to Paid Memberships Pro */
				esc_html__( 'If you have %s installed, you can also choose one or more AWeber lists to have members subscribed to for each membership level.', 'pmpro-aweber' ),
				'<a href="http://www.paidmembershipspro.com">Paid Memberships Pro</a>'
			);
		?></p>
		<p><?php esc_html_e( "Don't have an AWeber account?", 'pmpro-aweber' ); ?> <a href="http://www.aweber.com/?422729" target="_blank"><?php esc_html_e( 'Get one here.', 'pmpro-aweber' ); ?></a></p>
		
		<?php			
			settings_fields('pmproaw_options');
			do_settings_sections('pmproaw_options');			
		?>
		
		<p><br /></p>
						
		<div class="bottom-buttons">
			<input type="hidden" name="pmprot_options[set]" value="1" />
			<input type="submit" name="submit" class="button-primary" value="<?php esc_attr_e( 'Save Settings', 'pmpro-aweber' ); ?>">				
		</div>
		
	</form>
</div>
<?php
}

/*
Function to add links to the plugin action links
*/
function pmproaw_add_action_links($links) {
	
	$new_links = array(
			'<a href="' . esc_url( get_admin_url(NULL, 'options-general.php?page=pmproaw_options') ) . '">' . esc_html__( 'Settings', 'pmpro-aweber' ) . '</a>',
	);
	return array_merge($new_links, $links);
}
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'pmproaw_add_action_links');

/*
Function to add links to the plugin row meta
*/
function pmproaw_plugin_row_meta($links, $file) {
	if(strpos($file, 'pmpro-aweber.php') !== false)
	{
		$new_links = array(
			'<a href="' . esc_url('https://www.paidmembershipspro.com/add-ons/pmpro-aweber-integration/') . '" title="' . esc_attr__( 'View Documentation', 'pmpro-aweber' ) . '">' . esc_html__( 'Docs', 'pmpro-aweber' ) . '</a>',
			'<a href="' . esc_url('https://www.paidmembershipspro.com/support/') . '" title="' . esc_attr__( 'Visit Customer Support Forum', 'pmpro-aweber' ) . '">' . esc_html__( 'Support', 'pmpro-aweber' ) . '</a>',
		);
		$links = array_merge($links, $new_links);
	}
	return $links;
}
add_filter('plugin_row_meta', 'pmproaw_plugin_row_meta', 10, 2);

function pmproaw_option_unsubscribe()
{
	$options = get_option('pmproaw_options');	
	?>
	<select name="pmproaw_options[unsubscribe]">
		<option value="0" <?php selected($options['unsubscribe'], 0);?>><?php esc_html_e( 'No', 'pmpro-aweber' ); ?></option>
		<option value="1" <?php selected($options['unsubscribe'], 1);?>><?php esc_html_e( 'Yes (Only old level lists.)', 'pmpro-aweber' ); ?></option>
		<option value="all" <?php selected($options['unsubscribe'], "all");?>><?php esc_html_e( 'Yes (All other lists.)', 'pmpro-aweber' ); ?></option>
	</select>
	<small><?php esc_html_e( "Recommended: Yes. However, if you manage multiple lists in AWeber and have users subscribe outside of WordPress, you may want to choose No so contacts aren't unsubscribed from other lists when they register on your site.", 'pmpro-aweber' ); ?></small>
	<?php
}
