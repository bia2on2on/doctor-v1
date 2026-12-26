<?php
declare( strict_types=1 );

namespace ClinicCore\Application\Sms;

/**
 * CPMS-20261224-059 (box A) — the SMS setup guide, written for a buyer who is
 * not technical.
 *
 * The guide answers six questions in order: which provider to choose, where the
 * key comes from, how each pattern is created and approved, where the codes go,
 * how to send a test, and what the common errors mean and how to put each one
 * right. It also reports which of the four pattern events are ready.
 *
 * Provider steps are quoted from each provider's own official documentation and
 * each carries the URL it was read from. No menu name is invented: where the
 * official page does not name a menu, the guide says so in Persian and points at
 * the documentation URL instead.
 *
 * Nothing here sends a message and nothing here changes a setting. The guide only
 * reads what is already configured and renders Persian help text.
 */
final class SmsSetupGuide {

	/**
	 * The four events the box names as pattern events, with the Persian sentence a
	 * non-technical buyer needs for each one.
	 *
	 * @return array<string, array{label: string, what: string, why: string, ready_when: string}>
	 */
	public static function pattern_events(): array {
		return [
			'otp'                   => [
				'label'      => 'کد ورود بیمار',
				'what'       => 'بیمار برای ورود به پروندهٔ خود، یک کد یک‌بارمصرف با پیامک می‌گیرد.',
				'why'        => 'بدون این کد، بیمار نمی‌تواند وارد پروندهٔ خود شود.',
				'ready_when' => 'کد الگوی تأییدشدهٔ «کد ورود» در کادر همین رویداد وارد شده باشد.',
			],
			'appointment_confirmed' => [
				'label'      => 'تأیید نوبت',
				'what'       => 'پس از ثبت نوبت، پیامکی با تاریخ و ساعت نوبت برای بیمار می‌رود.',
				'why'        => 'بیمار زمان نوبت را فراموش نمی‌کند و مراجعهٔ بی‌خبر کم می‌شود.',
				'ready_when' => 'کد الگوی تأییدشدهٔ «تأیید نوبت» در کادر همین رویداد وارد شده باشد.',
			],
			'appointment_reminder'  => [
				'label'      => 'یادآوری نوبت',
				'what'       => 'پیش از زمان نوبت، یادآوری برای بیمار فرستاده می‌شود.',
				'why'        => 'نبودن این پیامک، پذیرش را با نوبت‌های فراموش‌شده روبه‌رو می‌کند.',
				'ready_when' => 'کد الگوی تأییدشدهٔ «یادآوری نوبت» در کادر همین رویداد وارد شده باشد.',
			],
			'recall'                => [
				'label'      => 'یادآور برگشت بیمار',
				'what'       => 'برای بیماری که پزشک برایش تاریخ برگشت تعیین کرده، یادآوری فرستاده می‌شود.',
				'why'        => 'بیمار برای ویزیت بعدی برمی‌گردد و پیگیری درمان منظم می‌ماند.',
				'ready_when' => 'کد الگوی تأییدشدهٔ «یادآور برگشت» در کادر همین رویداد وارد شده باشد.',
			],
		];
	}

	/**
	 * Which of the four pattern events are ready for one Clinic.
	 *
	 * @param array<string, mixed> $templates the `sms.templates` setting value.
	 *
	 * @return list<array{event: string, label: string, ready: bool, code: string, what: string, why: string, ready_when: string}>
	 */
	public static function status( array $templates ): array {
		$list = [];
		foreach ( self::pattern_events() as $event => $info ) {
			$code = '';
			if ( isset( $templates[ $event ] ) && is_array( $templates[ $event ] ) ) {
				$code = trim( (string) ( $templates[ $event ]['template_id'] ?? '' ) );
			}
			$list[] = [
				'event'      => $event,
				'label'      => (string) $info['label'],
				'ready'      => $code !== '',
				'code'       => $code,
				'what'       => (string) $info['what'],
				'why'        => (string) $info['why'],
				'ready_when' => (string) $info['ready_when'],
			];
		}

		return $list;
	}

	/** Whether each of the four pattern events has a code. */
	public static function all_ready( array $templates ): bool {
		foreach ( self::status( $templates ) as $row ) {
			if ( ! $row['ready'] ) {
				return false;
			}
		}

		return true;
	}

	/** How many of the four are ready. */
	public static function ready_count( array $templates ): int {
		$count = 0;
		foreach ( self::status( $templates ) as $row ) {
			if ( $row['ready'] ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * The provider-specific steps. Each entry was read from the provider's own
	 * official page, and `docs` carries that URL so the buyer can check it.
	 *
	 * `menu_note` is honest: where the official documentation does not name a menu,
	 * it says so instead of inventing one.
	 *
	 * @return array<string, array{label: string, docs: string, key_where: string, pattern_where: string, menu_note: string}>
	 */
	public static function provider_steps(): array {
		return [
			'ippanel'           => [
				'label'         => 'IPPanel (شامل MaxSMS)',
				'docs'          => 'https://ippanelcom.github.io/Edge-Document/docs/send/pattern',
				'key_where'     => 'مستندات رسمی IPPanel برای فراخوانی، یک «Authorization» می‌خواهد که همان کلید شماست. این کلید را از پنل کاربری خودتان می‌گیرید و در کادر «کلید» همین صفحه می‌گذارید.',
				'pattern_where' => 'مستندات رسمی می‌گوید ارسال الگو با بدنه‌ای انجام می‌شود که در آن sending_type روی "pattern" است و یک «code» دارد؛ آن «code» همان کد الگویی است که این افزونه از شما می‌خواهد.',
				'menu_note'     => 'مستندات رسمی IPPanel نام منوهای پنل کاربری را نمی‌نویسد؛ نام دقیق منو را در راهنمای خود پنل ببینید.',
			],
			'kavenegar'         => [
				'label'         => 'کاوه‌نگار (Kavenegar)',
				'docs'          => 'https://kavenegar.com/rest.html',
				'key_where'     => 'مستندات رسمی کاوه‌نگار نشانی را به شکل api.kavenegar.com/v1/{API-KEY}/… می‌سازد؛ یعنی کلید شما همان API-KEY است و از پنل کاوه‌نگار گرفته می‌شود.',
				'pattern_where' => 'مستندات رسمی برای ارسال الگو، مسیر verify/lookup.json را با پارامترهای token و template معرفی می‌کند؛ مقدار template همان کد الگوی شماست.',
				'menu_note'     => 'مستندات رسمی کاوه‌نگار نام منوهای پنل را نمی‌نویسد؛ نام دقیق منو را در راهنمای خود پنل ببینید.',
			],
			'melipayamak'       => [
				'label'         => 'ملی‌پیامک (Melipayamak)',
				'docs'          => 'https://docs.melipayamak.com/webservice-rest/rest-shared-number/rest-base-service-number?lang=fa',
				'key_where'     => 'مستندات رسمی ملی‌پیامک برای هر فراخوانی «username» و «password» می‌خواهد؛ همان نام کاربری و رمز پنل خودتان را در کادرهای همین صفحه می‌گذارید.',
				'pattern_where' => 'مستندات رسمی، مسیر BaseServiceNumber را با پارامتر bodyId معرفی می‌کند؛ bodyId عددی همان کد الگوی تأییدشدهٔ شماست.',
				'menu_note'     => 'مستندات رسمی ملی‌پیامک نام منوهای پنل را نمی‌نویسد؛ نام دقیق منو را در راهنمای خود پنل ببینید.',
			],
			'smsir'             => [
				'label'         => 'اس‌ام‌اس‌دات‌آی‌آر (SMS.ir)',
				'docs'          => 'https://sms.ir/rest-api/',
				'key_where'     => 'مستندات رسمی SMS.ir برای هر فراخوانی سرآیند X-API-KEY می‌خواهد؛ آن کلید را از پنل SMS.ir می‌گیرید.',
				'pattern_where' => 'مستندات رسمی، مسیر /v1/send/verify را با فیلد templateId معرفی می‌کند؛ templateId همان کد الگوی شماست.',
				'menu_note'     => 'مستندات رسمی SMS.ir نام منوهای پنل را نمی‌نویسد؛ نام دقیق منو را در راهنمای خود پنل ببینید.',
			],
			'farazsms'          => [
				'label'         => 'فراز اس‌ام‌اس (FarazSMS)',
				'docs'          => 'https://docs.farazsms.com/en/service/post-ws-v1-sms-pattern',
				'key_where'     => 'مستندات رسمی فراز اس‌ام‌اس نشانی پایه را api.iranpayamak.com و کلید را در سرآیند Api-Key معرفی می‌کند. این سرویس‌دهنده جدا از IPPanel است و نشانی و کلید خودش را دارد.',
				'pattern_where' => 'مستندات رسمی، مسیر /ws/v1/sms/pattern را با فیلد code معرفی می‌کند؛ code همان کد الگوی شماست.',
				'menu_note'     => 'مستندات رسمی فراز اس‌ام‌اس نام منوهای پنل را نمی‌نویسد؛ نام دقیق منو را در راهنمای خود پنل ببینید.',
			],
			'ghasedak'          => [
				'label'         => 'قاصدک (Ghasedak)',
				'docs'          => 'https://ghasedak.me/docs',
				'key_where'     => 'مستندات رسمی قاصدک برای هر فراخوانی سرآیند ApiKey می‌خواهد؛ آن کلید را از پنل قاصدک می‌گیرید.',
				'pattern_where' => 'مستندات رسمی، مسیر SendOtpWithParams را با فیلد templateName و پارامترهای param1…param10 معرفی می‌کند؛ templateName همان نام الگوی تأییدشدهٔ شماست.',
				'menu_note'     => 'مستندات رسمی قاصدک نام منوهای پنل را نمی‌نویسد؛ نام دقیق منو را در راهنمای خود پنل ببینید.',
			],
			'custom_connection' => [
				'label'         => 'اتصال سفارشی (وب‌سرویس خود مطب)',
				'docs'          => '',
				'key_where'     => 'این گزینه برای وب‌سرویسی است که خود مطب یا پشتیبان شما ساخته است. نشانی باید با https شروع شود و کلید را همان پشتیبان به شما می‌دهد.',
				'pattern_where' => 'در اتصال سفارشی، نشانی و نام فیلدها را پشتیبان شما می‌دهد؛ کد الگو را همان‌جا وارد کنید.',
				'menu_note'     => 'برای اتصال سفارشی مستندات عمومی وجود ندارد؛ مشخصات را از پشتیبان خود بگیرید.',
			],
		];
	}

	/**
	 * The common errors a buyer meets, what each one means and how to put it right.
	 *
	 * @return list<array{symptom: string, meaning: string, fix: string}>
	 */
	public static function common_errors(): array {
		return [
			[
				'symptom' => 'پیامک ارسال نمی‌شود و خطای «کد الگو» می‌بینم',
				'meaning' => 'برای این رویداد کد الگو وارد نشده است. افزونه پیامک را نمی‌فرستد تا هزینهٔ بی‌جا نشود.',
				'fix'     => 'متن آمادهٔ الگو را کپی کنید، در پنل سرویس‌دهنده ثبت و تأیید کنید، سپس کد تأییدشده را در کادر همان رویداد بگذارید.',
			],
			[
				'symptom' => 'خطای «کلید نامعتبر» یا «احراز هویت نشد» می‌بینم',
				'meaning' => 'کلید یا نام کاربری و رمز اشتباه وارد شده است.',
				'fix'     => 'کلید را دوباره از پنل سرویس‌دهنده کپی کنید و بدون فاصلهٔ اضافه در کادر بگذارید.',
			],
			[
				'symptom' => 'خطای «الگو تأیید نشده» یا «کد الگو معتبر نیست» می‌بینم',
				'meaning' => 'الگو هنوز در سرویس‌دهنده تأیید نشده است، یا کد واردشده با کد تأییدشده یکی نیست.',
				'fix'     => 'در پنل سرویس‌دهنده وضعیت الگو را ببینید؛ پس از تأیید، همان کد را عیناً وارد کنید.',
			],
			[
				'symptom' => 'خطای «اعتبار کافی نیست» می‌بینم',
				'meaning' => 'شارژ پنل سرویس‌دهنده تمام شده است.',
				'fix'     => 'پنل سرویس‌دهنده را شارژ کنید و دوباره «ارسال آزمایشی» را بزنید.',
			],
			[
				'symptom' => 'خطای «شمارهٔ فرستنده» یا «خط ارسال» می‌بینم',
				'meaning' => 'شمارهٔ فرستنده یا خط سرویس‌دهنده تعیین نشده یا به نام این پنل نیست.',
				'fix'     => 'در پنل سرویس‌دهنده یک خط یا شمارهٔ فرستندهٔ فعال بردارید و همان را در کادر مربوطه وارد کنید.',
			],
			[
				'symptom' => 'خطای «شمارهٔ گیرنده معتبر نیست» می‌بینم',
				'meaning' => 'شمارهٔ موبایل بیمار یا شمارهٔ آزمایشی درست نیست.',
				'fix'     => 'شماره را به شکل ۰۹۱۲۰۰۰۰۰۰۰ وارد کنید؛ فاصله و خط تیره را بردارید.',
			],
			[
				'symptom' => 'اتصال سفارشی خطای «نشانی مجاز نیست» می‌دهد',
				'meaning' => 'نشانی باید با https شروع شود و به یک نشانی عمومی اشاره کند؛ نشانی داخلی یا محلی پذیرفته نمی‌شود.',
				'fix'     => 'نشانی عمومی با گواهی معتبر را از پشتیبان خود بگیرید و آن را وارد کنید.',
			],
			[
				'symptom' => '«ارسال آزمایشی» موفق است ولی بیمار پیامک نمی‌گیرد',
				'meaning' => 'ارسال آزمایشی با متن دلخواه انجام می‌شود، ولی رویدادهای اصلی فقط با کد الگو فرستاده می‌شوند.',
				'fix'     => 'وضعیت چهار رویداد را در جدول همین صفحه ببینید و کد الگوی رویدادی را که «ناقص» نشان می‌دهد کامل کنید.',
			],
		];
	}

	/** The Persian sentence the box asks to state plainly. */
	public static function plain_statement(): string {
		return 'تا وقتی کد الگوها وارد و تأیید نشده باشد، کد ورود بیمار و یادآور نوبت برای هیچ بیماری فرستاده نمی‌شود.';
	}

	/** The Persian steps that do not depend on the provider. */
	public static function general_steps(): array {
		return [
			'گام ۱ — سرویس‌دهنده را از فهرست «سرویس‌دهندهٔ پیامک» انتخاب کنید. فقط کادرهای همان سرویس‌دهنده نشان داده می‌شود.',
			'گام ۲ — کلید یا نام کاربری و رمز را از پنل سرویس‌دهنده بردارید و در کادرهای همین صفحه وارد کنید. کلید پس از ذخیره دیگر نمایش داده نمی‌شود.',
			'گام ۳ — برای هر یک از چهار رویداد، متن آمادهٔ الگو را با دکمهٔ «کپی متن الگو» بردارید.',
			'گام ۴ — در پنل سرویس‌دهنده آن متن را به‌عنوان الگو ثبت کنید و منتظر تأیید بمانید.',
			'گام ۵ — کد الگوی تأییدشده را در کادر همان رویداد وارد کنید و «ذخیره» را بزنید.',
			'گام ۶ — با دکمهٔ «ارسال آزمایشی» یک پیامک برای شمارهٔ خودتان بفرستید. اگر خطایی دیدید، جدول خطاهای همین صفحه معنی و راه‌حل آن را می‌گوید.',
		];
	}
}
