<?php
declare( strict_types=1 );

namespace ClinicCore\Admin;

use ClinicCore\Auth\RolesAndCapabilities;

/**
 * CPMS-20261224-059 (box D) — one place that explains a refusal, an empty state
 * or a "do this first" case in Persian.
 *
 * The audit (CPMS-20261224-048, item S2) counted many screens that answer with a
 * bare «دسترسی ندارید» and give the reader nothing else. This helper turns that
 * into three short answers the box asks for: why the screen refused, who can put
 * it right, and a link to the place where it can be put right.
 *
 * The helper decides no permission. The caller has already run its own capability
 * check and already knows the request is refused; this class only decides which
 * Persian sentence and which link the reader is shown. A link is offered only
 * when the viewer may open the target screen, so following it does not produce a
 * second refusal.
 */
final class RefusalNotice {

	/**
	 * Screens a reader may be pointed at. Each entry carries the menu slug and the
	 * capability that screen itself requires.
	 */
	private const PLACES = [
		'staff'         => [ 'cpms-staff', RolesAndCapabilities::CONFIG, 'کاربران و دسترسی‌ها' ],
		'clinicians'    => [ 'cpms-clinicians', RolesAndCapabilities::CONFIG, 'پزشکان و برنامه کاری' ],
		'clinic'        => [ 'cpms-settings', RolesAndCapabilities::CONFIG, 'تنظیمات مطب' ],
		'wizard'        => [ 'cpms-wizard', RolesAndCapabilities::CONFIG, 'راه‌اندازی مطب' ],
		'locations'     => [ 'cpms-locations', RolesAndCapabilities::CONFIG, 'شعبه‌ها و محل‌ها' ],
		'roles'         => [ 'cpms-roles', 'manage_options', 'مجوزهای پیشرفته' ],
		'sms'           => [ 'cpms-sms', RolesAndCapabilities::SMS_CONFIG, 'تنظیمات پیامک' ],
		'patients'      => [ 'cpms-patients', RolesAndCapabilities::PATIENT_READ, 'بیماران' ],
		'dashboard'     => [ 'cpms-dashboard', RolesAndCapabilities::CONFIG, 'داشبورد' ],
		'doctor'        => [ 'cpms-doctor', RolesAndCapabilities::QUEUE_READ, 'امروز پزشک' ],
		'queue'         => [ 'cpms-queue', RolesAndCapabilities::QUEUE_READ, 'صف امروز' ],
		'clinic_choice' => [ 'cpms-clinic-management', RolesAndCapabilities::CONFIG, 'مدیریت مطب‌ها' ],
	];

	/**
	 * The Persian explanation for one refusal.
	 *
	 * @param string $reason_key  Which refusal this is; one of the REASON_* keys.
	 * @param string $who_fixes   The Persian sentence naming who can put it right.
	 *
	 * @return array{title: string, why: string, who: string, link_url: string, link_label: string}
	 */
	public static function explain( string $reason_key, string $who_fixes = '' ): array {
		$reasons = self::reasons();
		$row     = $reasons[ $reason_key ] ?? $reasons['generic'];

		$who = $who_fixes;
		if ( $who === '' ) {
			$who = (string) $row['who'];
		}

		$place      = self::PLACES[ (string) $row['place'] ] ?? null;
		$link_url   = '';
		$link_label = '';
		if ( $place !== null && self::viewer_may_open( (string) $place[1] ) ) {
			$link_url   = self::url_for( (string) $place[0] );
			$link_label = (string) $place[2];
		}

		return [
			'title'      => (string) $row['title'],
			'why'        => (string) $row['why'],
			'who'        => $who,
			'link_url'   => $link_url,
			'link_label' => $link_label,
		];
	}

	/**
	 * Print the refusal and stop. The caller has already decided the request is
	 * refused and already sent its own 403; this replaces the bare message.
	 */
	public static function die_with( string $reason_key, int $status = 403, string $who_fixes = '' ): never {
		$text = self::explain( $reason_key, $who_fixes );

		$html  = '<div dir="rtl" style="max-width:640px;margin:2rem auto;font-family:Tahoma,sans-serif;line-height:1.9">';
		$html .= '<h1 style="font-size:1.4rem">' . esc_html( $text['title'] ) . '</h1>';
		$html .= '<p><strong>چرا:</strong> ' . esc_html( $text['why'] ) . '</p>';
		$html .= '<p><strong>چه کسی می‌تواند درستش کند:</strong> ' . esc_html( $text['who'] ) . '</p>';
		if ( $text['link_url'] !== '' ) {
			$html .= '<p><a class="button button-primary" href="' . esc_url( $text['link_url'] ) . '">'
				. esc_html( 'رفتن به «' . $text['link_label'] . '»' ) . '</a></p>';
		} else {
			$html .= '<p>برای دیدن صفحهٔ مربوطه دسترسی ندارید؛ همین متن را به مدیر مطب بدهید.</p>';
		}
		$html .= '</div>';

		wp_die( $html, '', [ 'response' => $status ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each value above passed through esc_html()/esc_url() while the string was built.
	}

	/**
	 * The same explanation as a block for a screen that renders in place instead of
	 * stopping — an empty state or a "do this first" notice.
	 */
	public static function render_notice( string $reason_key, string $who_fixes = '', bool $inline = false ): void {
		$text = self::explain( $reason_key, $who_fixes );

		echo '<div class="notice notice-warning' . ( $inline ? ' inline' : '' ) . '" dir="rtl" style="padding:12px 16px"><p><strong>'
			. esc_html( $text['title'] ) . '</strong></p>'
			. '<p>' . esc_html( $text['why'] ) . '</p>'
			. '<p>' . esc_html( 'چه کسی می‌تواند درستش کند: ' . $text['who'] ) . '</p>';
		if ( $text['link_url'] !== '' ) {
			echo '<p><a href="' . esc_url( $text['link_url'] ) . '">'
				. esc_html( 'رفتن به «' . $text['link_label'] . '»' ) . '</a></p>';
		}
		echo '</div>';
	}

	/** A link to one of the known screens, or an empty string when the viewer may not open it. */
	public static function link_to( string $place_key ): string {
		$place = self::PLACES[ $place_key ] ?? null;
		if ( $place === null || ! self::viewer_may_open( (string) $place[1] ) ) {
			return '';
		}

		return self::url_for( (string) $place[0] );
	}

	/** The Persian label of one of the known screens. */
	public static function label_of( string $place_key ): string {
		$place = self::PLACES[ $place_key ] ?? null;

		return $place === null ? '' : (string) $place[2];
	}

	/**
	 * The sentences. `who` names the role in plain words, because the reader of a
	 * refusal is by definition someone who does not hold the capability.
	 *
	 * @return array<string, array{title: string, why: string, who: string, place: string}>
	 */
	private static function reasons(): array {
		return [
			'generic'              => [
				'title' => 'شما به این بخش دسترسی ندارید',
				'why'   => 'حساب شما مجوز لازم برای دیدن این صفحه را ندارد.',
				'who'   => 'مدیر مطب یا مدیر سایت می‌تواند این مجوز را به حساب شما بدهد.',
				'place' => 'staff',
			],
			'recall_read_only'     => [
				'title' => 'تاریخچهٔ یادآورها برای شما خواندنی است.',
				'why'   => 'ثبت یا تغییر یادآور برای این پزشک در دسترس شما نیست.',
				'who'   => 'از مدیر مطب بخواهید نقش و دسترسی شما را در بخش کاربران و دسترسی‌ها بررسی کند.',
				'place' => 'staff',
			],
			'no_capability'        => [
				'title' => 'شما به این بخش دسترسی ندارید',
				'why'   => 'این صفحه به یک مجوز مشخص نیاز دارد و آن مجوز به حساب شما داده نشده است.',
				'who'   => 'مدیر مطب از صفحهٔ «کاربران و دسترسی‌ها» می‌تواند مجوز را اضافه کند.',
				'place' => 'staff',
			],
			'no_clinic_membership' => [
				'title' => 'حساب شما به هیچ مطبی وصل نیست',
				'why'   => 'اطلاعات هر مطب فقط به کسی نشان داده می‌شود که در همان مطب عضویت فعال داشته باشد. حساب شما عضویت فعال ندارد.',
				'who'   => 'مدیر مطب باید شما را در «کاربران و دسترسی‌ها» به مطب اضافه کند و نقش‌تان را تعیین کند.',
				'place' => 'staff',
			],
			'clinic_not_allowed'   => [
				'title' => 'به این مطب دسترسی ندارید',
				'why'   => 'شما عضو مطب دیگری هستید یا عضویت این مطب برای شما فعال نیست.',
				'who'   => 'مدیر همین مطب می‌تواند عضویت شما را فعال کند.',
				'place' => 'staff',
			],
			'no_doctor_profile'    => [
				'title' => 'حساب شما به پروفایل پزشک وصل نیست',
				'why'   => 'صفحهٔ «امروز پزشک» پروندهٔ بیمارانِ همان پزشک را نشان می‌دهد، پس لازم است حساب کاربری شما به یک پروفایل پزشک فعال وصل شده باشد. چنین پروفایلی برای حساب شما پیدا نشد.',
				'who'   => 'مدیر مطب از صفحهٔ «پزشکان و برنامه کاری» می‌تواند حساب شما را به پروفایل پزشک وصل کند.',
				'place' => 'clinicians',
			],
			'doctor_page_refused'  => [
				'title' => 'شما به صفحهٔ «امروز پزشک» دسترسی ندارید',
				'why'   => 'این صفحه فقط برای کسی است که مجوز دیدن صف بیماران را دارد و به یک پروفایل پزشک فعال وصل است.',
				'who'   => 'مدیر مطب می‌تواند مجوز صف بیماران را بدهد و حساب شما را به پروفایل پزشک وصل کند.',
				'place' => 'clinicians',
			],
			'patient_page_refused' => [
				'title' => 'شما به پروندهٔ بیماران دسترسی ندارید',
				'why'   => 'دیدن فهرست بیماران به مجوز «خواندن پروندهٔ بیمار» و عضویت فعال در همان مطب نیاز دارد.',
				'who'   => 'مدیر مطب از «کاربران و دسترسی‌ها» می‌تواند این مجوز را به نقش شما اضافه کند.',
				'place' => 'staff',
			],
			'finance_refused'      => [
				'title' => 'شما به بخش مالی دسترسی ندارید',
				'why'   => 'اطلاعات مالی هر مطب فقط به کسی نشان داده می‌شود که مجوز مالی همان مطب را داشته باشد.',
				'who'   => 'مدیر مطب می‌تواند مجوز مالی را به نقش شما بدهد.',
				'place' => 'staff',
			],
			'sms_refused'          => [
				'title' => 'شما به تنظیمات پیامک دسترسی ندارید',
				'why'   => 'کلید سامانهٔ پیامک و کد الگوها اطلاعات محرمانهٔ مطب است، پس این صفحه مجوز جداگانه می‌خواهد.',
				'who'   => 'مدیر مطب یا مدیر سایت می‌تواند مجوز تنظیم پیامک را بدهد.',
				'place' => 'sms',
			],
			'no_clinic_selected'   => [
				'title' => 'برای دیدن اطلاعات، یک مطب را انتخاب کنید',
				'why'   => 'حساب شما به بیش از یک مطب دسترسی دارد و سیستم نمی‌داند کدام مطب را می‌خواهید.',
				'who'   => 'خودتان می‌توانید از فهرست بالای صفحه مطب را انتخاب کنید.',
				'place' => 'clinic_choice',
			],
			'no_page_for_you'      => [
				'title' => 'هنوز صفحه‌ای برای حساب شما آماده نشده است',
				'why'   => 'حساب شما مجوزهای لازم برای باز کردن صفحه‌های مدیریتی را ندارد و به هیچ مطبی هم وصل نیست.',
				'who'   => 'مدیر سایت یا مدیر مطب باید نقش و عضویت شما را تعیین کند.',
				'place' => 'staff',
			],
			'sms_patterns_missing' => [
				'title' => 'کد الگوی پیامک کامل نیست',
				'why'   => 'کد ورود بیمار و یادآورها تا وقتی کد الگو در سامانهٔ پیامک ثبت و تأیید نشود ارسال نمی‌شوند.',
				'who'   => 'مدیر مطب می‌تواند کدها را از راهنمای گام‌به‌گام همین صفحه وارد کند.',
				'place' => 'sms',
			],
			'no_patient_found'     => [
				'title' => 'بیمار پیدا نشد',
				'why'   => 'شماره یا نامی که جست‌وجو شد در پرونده‌های این مطب نیست، یا پرونده بایگانی شده است.',
				'who'   => 'خودتان می‌توانید از صفحهٔ «بیماران» پروندهٔ تازه بسازید یا جست‌وجو را تغییر دهید.',
				'place' => 'patients',
			],
		];
	}

	/** Whether the reader holds the capability the target screen itself needs. */
	private static function viewer_may_open( string $capability ): bool {
		if ( $capability === 'manage_options' ) {
			return current_user_can( 'manage_options' );
		}

		return current_user_can( $capability );
	}

	/** The admin URL of a menu slug. */
	private static function url_for( string $slug ): string {
		return admin_url( 'admin.php?page=' . $slug );
	}
}
