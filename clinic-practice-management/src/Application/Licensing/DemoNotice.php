<?php

declare( strict_types=1 );

namespace ClinicCore\Application\Licensing;

use ClinicCore\Bootstrap\App;

/** Demonstration notice. */
final class DemoNotice {
	/** Escaped notice markup. */
	public static function markup(): string {
		try {
			if ( ! ( new DemoLimits( App::db() ) )->isDemo() ) {
				return '';
			}
		} catch ( \Throwable $exception ) {
			return '';
		}

		return '<div class="cpms-demo-notice" role="status" dir="rtl" style="padding:12px;margin:12px 0;background:#fff3cd;color:#382a13;border:2px solid #a66b15">'
			. esc_html__( 'نسخهٔ نمایشی — برای ادامه، کلید مجوز وارد کنید', 'cpms' ) . '</div>';
	}

	/** Print the notice. */
	public static function render(): void {
		echo wp_kses_post( self::markup() );
	}
}
