<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Auth\RolesAndCapabilities as Caps;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Time\PersianDigits;

final class MenuNavigation {
	private const GROUPS = array(
		'daily'    => array( 'کار روزانه', 'dashicons-dashboard', array( 'cpms-dashboard' => 'پیشخوان', 'cpms-patients' => 'بیماران', 'cpms-finance' => 'دریافت و تسویه', 'cpms-reports' => 'گزارش‌ها', 'cpms-queue' => 'صف امروز', 'cpms-doctor' => 'امروز پزشک', 'cpms-patient-csv-import' => 'درون‌ریزی بیماران' ) ),
		'building' => array( 'مطب‌ها', 'dashicons-building', array( 'cpms-organizations&section=building' => 'مطب‌ها' ) ),
		'people'   => array( 'افراد و محل‌ها', 'dashicons-groups', array( 'cpms-clinicians' => 'پزشکان و شیفت‌ها', 'cpms-staff' => 'کارکنان و دسترسی‌ها', 'cpms-locations' => 'شعبه‌ها', 'cpms-roles' => 'مجوزهای پیشرفته' ) ),
		'settings' => array( 'تنظیمات', 'dashicons-admin-settings', array( 'cpms-settings&section=practice' => 'اطلاعات مطب', 'cpms-settings&section=booking' => 'نوبت‌دهی', 'cpms-settings&section=files' => 'پرونده و فایل‌ها', 'cpms-settings&section=fees' => 'مالی', 'cpms-settings&section=appearance' => 'ظاهر', 'cpms-settings&section=print' => 'چاپ اسناد', 'cpms-settings&tab=sms' => 'پیامک', 'cpms-settings&section=retention' => 'ورود و نگهداری داده' ) ),
		'pages'    => array( 'برگه‌های افزونه', 'dashicons-admin-page', array( 'cpms-settings&section=owned' => 'مدیریت برگه‌ها', 'cpms-settings&section=codes' => 'کدهای آماده' ) ),
		'health'   => array( 'سلامت سیستم', 'dashicons-heart', array( 'cpms-system&section=status' => 'وضعیت فعلی', 'cpms-system&section=backup' => 'پشتیبان‌گیری', 'cpms-system&section=update' => 'به‌روزرسانی', 'cpms-system&section=license' => 'مجوز' ) ),
		'start'    => array( 'شروع کار', 'dashicons-flag', array( 'cpms-wizard' => 'راهنمای راه‌اندازی' ) ),
	);

	public const DESCRIPTIONS = array(
		'cpms-dashboard'  => 'خلاصهٔ امروز مطب و راه‌های ورود کارکنان را ببینید.',
		'cpms-patients'   => 'بیمار را پیدا کنید یا مشخصات او را ثبت کنید.',
		'cpms-finance'    => 'دریافتی‌ها، بدهی‌ها و تسویه‌های مجاز مطب را پیگیری کنید.',
		'cpms-reports'    => 'گزارش دلخواه و بازهٔ زمانی آن را انتخاب کنید.',
		'cpms-clinicians' => 'پزشکان، شیفت‌ها و روزهای مرخصی را مدیریت کنید.',
		'cpms-staff'      => 'کارکنان و اختیار هر عضو را در مطب انتخاب کنید.',
		'cpms-locations'  => 'اطلاعات شعبه‌های همین مطب را ببینید و تغییر دهید.',
		'cpms-wizard'     => 'مراحل آماده‌سازی مطب را به ترتیب دنبال کنید.',
		'practice'        => 'نام، نشانی و تلفن مطب را ببینید و تغییر دهید.',
		'booking'         => 'مهلت‌ها و سقف نوبت آنلاین این مطب را تعیین کنید.',
		'files'           => 'محدودیت فعلی فایل‌های این مطب را ببینید.',
		'fees'            => 'فهرست خدمات و نرخ ثبت‌شده برای این مطب را ببینید.',
		'appearance'      => 'نشانِ (لوگوی) همین مطب را بارگذاری یا بردارید.',
		'print'           => 'اندازهٔ کاغذ و سربرگ و پانوشتِ اسناد چاپی همین مطب را تنظیم کنید.',
		'retention'       => 'مدت اعتبار رمز ورود و نگهداری داده‌های مطب را ببینید.',
		'sms'             => 'فرستنده و پیام‌های مطب را تنظیم کنید.',
		'status'          => 'وضعیت میزبان و کارهای زمان‌بندی‌شده را بررسی کنید.',
		'backup'          => 'نسخه بسازید، آن را بررسی کنید یا داده‌ها را بازیابی کنید.',
		'update'          => 'از نسخهٔ تازه آگاه شوید و زمان بررسی بعدی را تنظیم کنید.',
		'license'         => 'وضعیت مجوز نصب را ببینید و آن را فعال کنید.',
	);

	public static function eligible( string $page ): bool {
		return isset( CpmsAdminMenu::PAGES[ $page ] ) && current_user_can( CpmsAdminMenu::PAGES[ $page ][2] );
	}

	public static function section(): string {
		return isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- شناسهٔ نمای خواندنی
	}

	/** نمایش پس از بررسی دسترسی هسته؛ ثبت صفحه و پردازش فرم نزد صاحب مسیر باقی می‌ماند. */
	public static function sidebar(): void {
		$parent = CpmsAdminMenu::parent_slug();
		$rows   = array_column( $GLOBALS['submenu'][ $parent ] ?? array(), null, 2 );
		if ( P3BuildingPractices::buildings() ) {
			$rows['cpms-organizations'] = array( 'مطب‌ها', 'read', 'cpms-organizations' );
		} else {
			unset( $rows['cpms-organizations'] );
		}
		if ( empty( $rows ) ) {
			return;
		}
		$active = isset( $GLOBALS['plugin_page'] ) ? (string) $GLOBALS['plugin_page'] : '';
		$part   = self::section();
		if ( 'cpms-settings' === $active && isset( $_GET['tab'] ) && 'sms' === $_GET['tab'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- نمای پیامک
			$active .= '&tab=sms';
		} elseif ( '' !== $part ) {
			$active .= '&section=' . $part;
		}
		foreach ( self::GROUPS as $group => $definition ) {
			list( $label, $icon, $pages ) = $definition;
			$key                          = 'cpms-nav-' . $group;
			$links                        = array();
			$current                      = '';
			$description                  = '';
			foreach ( $pages as $target => $name ) {
				$page = explode( '&', $target )[0];
				if ( 'pages' === $group && ! AdminClinicSelector::choices( get_current_user_id(), Caps::CONFIG ) && ( ! current_user_can( 'manage_options' ) || 'cpms-settings&section=codes' === $target ) ) {
					continue;
				}
				if ( ! isset( $rows[ $page ] ) || ! current_user_can( $rows[ $page ][1] ) || ( 'cpms-settings&tab=sms' === $target && ! isset( SettingsAdmin::allowed_tabs()['sms'] ) ) ) {
					continue;
				}
				$url            = 'admin.php?page=' . $target;
				$links[ $name ] = $url;
				add_submenu_page( $key, $name, $name, $rows[ $page ][1], esc_url( $url ) );
				if ( $active === $target ) {
					$current     = $name;
					$description = self::DESCRIPTIONS[ $target ] ?? '';
					add_filter( 'parent_file', static fn() => $key );
					add_filter( 'submenu_file', static fn() => esc_url( $url ) );
				}
			}
			if ( '' !== $current ) {
				add_action(
                    'all_admin_notices',
                    static function () use ( $links, $current, $description ): void {
						if ( count( $links ) > 1 ) {
							self::sibling_links( $links, $current, AdminClinicSelector::requested_clinic_id( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- انتخاب دوباره در مقصد بررسی می‌شود.
						}
						if ( '' !== $description ) {
							echo '<p class="wrap">' . esc_html( $description ) . '</p>';
						}
					}
                );
			}
			if ( ! empty( $GLOBALS['submenu'][ $key ] ) ) {
				add_menu_page( $label, $label, 'read', $key, '', $icon );
			}
		}
		remove_menu_page( $parent );
		unset( $GLOBALS['submenu'][ $parent ] );
	}

	/** @param array<string,string> $links پیوندهای مجاز همین گروه */
	public static function sibling_links( array $links, string $current, ?int $clinic_id ): void {
		echo '<nav class="wrap" data-cpms-siblings aria-label="صفحه‌های همین بخش" style="display:flex;flex-wrap:wrap;gap:.5rem">';
		foreach ( $links as $name => $path ) {
			$url = admin_url( $path );
			if ( null !== $clinic_id && $clinic_id > 0 ) {
				$url = add_query_arg( 'clinic_id', $clinic_id, $url );
			}
			if ( $name === $current ) {
				echo '<a class="button button-primary" aria-current="page" href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
			} else {
				echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
			}
		}
		echo '</nav>';
	}

	/**
	 * نشانکِ نتیجهٔ ذخیرهٔ بخش‌های P2 — فقط‌خواندنی و بدونِ اثرِ جانبی.
	 *
	 * با filter_input خوانده می‌شود تا پاک‌سازی همان‌جا در مرزِ ورودی انجام شود و
	 * این فایلِ مشترک هیچ استثنای سبک‌نویسیِ تازه‌ای نگیرد.
	 */
	private static function posted_notice(): string {
		$notice = filter_input( INPUT_GET, 'cpms_p2_notice', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		return is_string( $notice ) ? $notice : '';
	}

	public static function settings( string $section ): bool {
		$labels = self::GROUPS['settings'][2];
		$key    = 'cpms-settings&section=' . $section;
		if ( ! isset( $labels[ $key ] ) ) {
			return false;
		}
		$user    = get_current_user_id();
		$id      = AdminClinicSelector::requested_clinic_id( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- گزینش مطب برای نمایش
		$choices = AdminClinicSelector::choices( $user, Caps::CONFIG );
		if ( null === $id ) {
			// کاربرِ تک‌مطبی نباید مطب را خودش انتخاب کند؛ فقط وقتی هیچ مطبی
			// خواسته نشده و دقیقاً یک گزینهٔ مجاز هست. مجوز دوباره بررسی می‌شود.
			$sole = AdminClinicSelector::sole_choice( $user, Caps::CONFIG );
			if ( null !== $sole ) {
				$id = $sole;
			}
		}
		$scope = AdminClinicSelector::establish( $user, $id, Caps::CONFIG );
		echo '<div class="wrap" dir="rtl"><h1>' . esc_html( $labels[ $key ] ) . '</h1><p>' . esc_html( self::DESCRIPTIONS[ $section ] ) . '</p>';
		if ( 'files' === $section ) {
			// زمان نگهداری پرونده دیگر در این توضیح نیست؛ به بخشِ خودش پیوند می‌خورد.
			$retention_url = admin_url( 'admin.php?page=cpms-settings&section=retention' );
			if ( null !== $id && $id > 0 ) {
				$retention_url = add_query_arg( 'clinic_id', $id, $retention_url );
			}
			echo '<p><a href="' . esc_url( $retention_url ) . '">' . esc_html( 'مدت نگهداری پرونده و سابقهٔ حسابرسی در بخش «ورود و نگهداری داده» است؛ آنجا ببینید.' ) . '</a></p>';
		}
		AdminClinicSelector::render_selector( 'cpms-settings', 'cpms-menu-clinic', $choices, $scope ? (int) $id : 0, 'مطب', array( 'section' => $section ) );
		if ( ! $scope ) {
			if ( array() === $choices ) {
				AdminClinicSelector::render_no_practice_notice();
			} else {
				echo '<p>برای دیدن اطلاعات، یک مطب مجاز را انتخاب کنید.</p>';
			}
			echo '</div>';
			return true;
		}
		if ( 'retention' === $section ) {
			echo '<p>حدود رمز یک‌بارمصرف فقط خواندنی است. ورود دومرحله‌ای کارکنان: بدهی. مدت نگهداری پرونده و سابقهٔ حسابرسی اطلاعاتی است؛ حذف خودکار انجام نمی‌شود.</p>';
		}
		// P2-028: «پرونده و فایل‌ها»، «مالی» و «ظاهر» دیگر فقط‌خواندنی نیستند؛ بدنه و
		// ذخیرهٔ آن‌ها در کلاسِ خودشان است تا ویرایشِ این فایلِ مشترک کمینه بماند.
		if ( PracticeSettingsP2::handles( $section ) ) {
			PracticeSettingsP2::render_notice( self::posted_notice() );
			PracticeSettingsP2::render( $section, (int) $id, (int) $user );
			echo '</div>';

			return true;
		}
		// بخش‌هایی که خودشان فرم دارند (P1: «اطلاعات مطب» و «نوبت‌دهی»؛ بخش‌های
		// بسته‌های موازی از همین ثبت‌نام رد می‌شوند) — نوشتن با ClinicSettingsPage
		// است، نه با این نما؛ اعتبارسنجی و ممیزی همان‌جا انجام می‌شود.
		if ( ClinicSettingsPage::owns( $section ) ) {
			ClinicSettingsPage::render_section( $section, (int) $scope->clinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.
			echo '</div>';
			return true;
		}
		$values = array();
		if ( 'practice' === $section ) {
			$row = App::clinicRepository()->find( (int) $id );
			foreach ( array( 'نام' => 'name', 'نشانی' => 'address', 'تلفن' => 'phone', 'منطقهٔ زمانی' => 'timezone' ) as $label => $field ) {
				$values[ $label ] = $row[ $field ] ?? 'ثبت نشده';
			}
		} elseif ( 'fees' === $section ) {
			foreach ( ( new \ClinicCore\Infrastructure\Repository\ServiceRepository( App::db() ) )->all( (int) $id, true ) as $service ) {
				$values[ $service['name'] ] = PersianDigits::format_number( (float) $service['price'] ) . ' ریال';
			}
			if ( empty( $values ) ) {
				echo '<p>هنوز خدمتی با تعرفهٔ فعال ثبت نشده است.</p>';
			}
		} else {
			$fields   = array(
				'booking'   => array( 'مدت هر نوبت (دقیقه)' => 'booking.duration_default_min', 'ظرفیت هر نوبت' => 'booking.slot_capacity_default', 'بازهٔ رزرو (روز)' => 'booking.max_future_days', 'حداقل فاصله تا نوبت (ساعت)' => 'booking.min_lead_hours', 'مهلت لغو (ساعت)' => 'booking.cancel_deadline_hours' ),
				'files'     => array( 'حجم هر فایل (بایت)' => 'files.max_upload_bytes', 'نگهداری پرونده (سال)' => 'retention.record_years' ),
				'retention' => array( 'اعتبار رمز ورود (ثانیه)' => 'otp.ttl_sec', 'نگهداری سابقهٔ تغییرات (سال)' => 'retention.audit_years', 'نگهداری پرونده (سال)' => 'retention.record_years' ),
			);
			$settings = App::settingsFactory()->forClinic( (int) $id );
			foreach ( $fields[ $section ] as $label => $field ) {
				$values[ $label ] = PersianDigits::digits( (string) $settings->get( $field ) );
			}
		}
		echo '<dl>';
		foreach ( $values as $label => $value ) {
			echo '<dt><strong>' . esc_html( (string) $label ) . '</strong></dt><dd>' . esc_html( (string) $value ) . '</dd>';
		}
		echo '</dl></div>';
		return true;
	}
}
