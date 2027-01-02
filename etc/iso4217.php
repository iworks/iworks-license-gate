<?php
/**
 * ISO 4217 active currency and fund codes (List One) with names.
 *
 * Source: ISO 4217 active codes (https://www.iso.org/iso-4217-currency-codes.html).
 * English currency names follow the official ISO list as published by
 * iban.com (https://www.iban.com/currency-codes); country names follow
 * the Unicode CLDR data (https://cldr.unicode.org). Each entry has:
 *  - "i18n":    official English currency name, wrapped in __() —
 *               already the translated currency name at runtime;
 *  - "english": the untranslated English currency name;
 *  - "native": the currency name in the issuing country's language
 *               (local name, untranslated);
 *  - "country": array with the issuing country or organization:
 *      - "i18n":    English country name wrapped in __() — already the
 *                   translated country name at runtime;
 *      - "english": the untranslated English country name;
 *      - "native": the country name in its own language.
 *
 * @package iworks_license_gate
 */

// This data file is only ever loaded from WordPress context, so the
// names can safely pass through __() to make them translatable.
return array(
	'AED' => array(
		'i18n'    => __( 'UAE Dirham', 'iworks-license-gate' ),
		'english' => 'UAE Dirham',
		'native'  => 'درهم إماراتي',
		'country' => array(
			'i18n'    => __( 'United Arab Emirates', 'iworks-license-gate' ),
			'english' => 'United Arab Emirates',
			'native'  => 'الإمارات العربية المتحدة',
		),
	),
	'AFN' => array(
		'i18n'    => __( 'Afghani', 'iworks-license-gate' ),
		'english' => 'Afghani',
		'native'  => 'افغانی افغانستان',
		'country' => array(
			'i18n'    => __( 'Afghanistan', 'iworks-license-gate' ),
			'english' => 'Afghanistan',
			'native'  => 'افغانستان',
		),
	),
	'ALL' => array(
		'i18n'    => __( 'Lek', 'iworks-license-gate' ),
		'english' => 'Lek',
		'native'  => 'Albanian Lek',
		'country' => array(
			'i18n'    => __( 'Albania', 'iworks-license-gate' ),
			'english' => 'Albania',
			'native'  => 'Shqipëria',
		),
	),
	'AMD' => array(
		'i18n'    => __( 'Armenian Dram', 'iworks-license-gate' ),
		'english' => 'Armenian Dram',
		'native'  => 'Armenian Dram',
		'country' => array(
			'i18n'    => __( 'Armenia', 'iworks-license-gate' ),
			'english' => 'Armenia',
			'native'  => 'Հայաստան',
		),
	),
	'AOA' => array(
		'i18n'    => __( 'Kwanza', 'iworks-license-gate' ),
		'english' => 'Kwanza',
		'native'  => 'Kwanza angolano',
		'country' => array(
			'i18n'    => __( 'Angola', 'iworks-license-gate' ),
			'english' => 'Angola',
			'native'  => 'Angola',
		),
	),
	'ARS' => array(
		'i18n'    => __( 'Argentine Peso', 'iworks-license-gate' ),
		'english' => 'Argentine Peso',
		'native'  => 'peso argentino',
		'country' => array(
			'i18n'    => __( 'Argentina', 'iworks-license-gate' ),
			'english' => 'Argentina',
			'native'  => 'Argentina',
		),
	),
	'AUD' => array(
		'i18n'    => __( 'Australian Dollar', 'iworks-license-gate' ),
		'english' => 'Australian Dollar',
		'native'  => 'Australian Dollar',
		'country' => array(
			'i18n'    => __( 'Australia', 'iworks-license-gate' ),
			'english' => 'Australia',
			'native'  => 'Australia',
		),
	),
	'AWG' => array(
		'i18n'    => __( 'Aruban Florin', 'iworks-license-gate' ),
		'english' => 'Aruban Florin',
		'native'  => 'Arubaanse gulden',
		'country' => array(
			'i18n'    => __( 'Aruba', 'iworks-license-gate' ),
			'english' => 'Aruba',
			'native'  => 'Aruba',
		),
	),
	'AZN' => array(
		'i18n'    => __( 'Azerbaijan Manat', 'iworks-license-gate' ),
		'english' => 'Azerbaijan Manat',
		'native'  => 'Azərbaycan Manatı',
		'country' => array(
			'i18n'    => __( 'Azerbaijan', 'iworks-license-gate' ),
			'english' => 'Azerbaijan',
			'native'  => 'Azərbaycan',
		),
	),
	'BAM' => array(
		'i18n'    => __( 'Convertible Mark', 'iworks-license-gate' ),
		'english' => 'Convertible Mark',
		'native'  => 'Bosanskohercegovačka konvertibilna marka',
		'country' => array(
			'i18n'    => __( 'Bosnia & Herzegovina', 'iworks-license-gate' ),
			'english' => 'Bosnia & Herzegovina',
			'native'  => 'Bosna i Hercegovina',
		),
	),
	'BBD' => array(
		'i18n'    => __( 'Barbados Dollar', 'iworks-license-gate' ),
		'english' => 'Barbados Dollar',
		'native'  => 'Barbadian Dollar',
		'country' => array(
			'i18n'    => __( 'Barbados', 'iworks-license-gate' ),
			'english' => 'Barbados',
			'native'  => 'Barbados',
		),
	),
	'BDT' => array(
		'i18n'    => __( 'Taka', 'iworks-license-gate' ),
		'english' => 'Taka',
		'native'  => 'বাংলাদেশী টাকা',
		'country' => array(
			'i18n'    => __( 'Bangladesh', 'iworks-license-gate' ),
			'english' => 'Bangladesh',
			'native'  => 'বাংলাদেশ',
		),
	),
	'BHD' => array(
		'i18n'    => __( 'Bahraini Dinar', 'iworks-license-gate' ),
		'english' => 'Bahraini Dinar',
		'native'  => 'دينار بحريني',
		'country' => array(
			'i18n'    => __( 'Bahrain', 'iworks-license-gate' ),
			'english' => 'Bahrain',
			'native'  => 'البحرين',
		),
	),
	'BIF' => array(
		'i18n'    => __( 'Burundi Franc', 'iworks-license-gate' ),
		'english' => 'Burundi Franc',
		'native'  => 'franc burundais',
		'country' => array(
			'i18n'    => __( 'Burundi', 'iworks-license-gate' ),
			'english' => 'Burundi',
			'native'  => 'Burundi',
		),
	),
	'BMD' => array(
		'i18n'    => __( 'Bermudian Dollar', 'iworks-license-gate' ),
		'english' => 'Bermudian Dollar',
		'native'  => 'Bermudan Dollar',
		'country' => array(
			'i18n'    => __( 'Bermuda', 'iworks-license-gate' ),
			'english' => 'Bermuda',
			'native'  => 'Bermuda',
		),
	),
	'BND' => array(
		'i18n'    => __( 'Brunei Dollar', 'iworks-license-gate' ),
		'english' => 'Brunei Dollar',
		'native'  => 'Dolar Brunei',
		'country' => array(
			'i18n'    => __( 'Brunei', 'iworks-license-gate' ),
			'english' => 'Brunei',
			'native'  => 'Brunei',
		),
	),
	'BOB' => array(
		'i18n'    => __( 'Boliviano', 'iworks-license-gate' ),
		'english' => 'Boliviano',
		'native'  => 'boliviano',
		'country' => array(
			'i18n'    => __( 'Bolivia', 'iworks-license-gate' ),
			'english' => 'Bolivia',
			'native'  => 'Bolivia',
		),
	),
	'BOV' => array(
		'i18n'    => __( 'Mvdol', 'iworks-license-gate' ),
		'english' => 'Mvdol',
		'native'  => 'MVDOL boliviano',
		'country' => array(
			'i18n'    => __( 'Bolivia', 'iworks-license-gate' ),
			'english' => 'Bolivia',
			'native'  => 'Bolivia',
		),
	),
	'BRL' => array(
		'i18n'    => __( 'Brazilian Real', 'iworks-license-gate' ),
		'english' => 'Brazilian Real',
		'native'  => 'Real brasileiro',
		'country' => array(
			'i18n'    => __( 'Brazil', 'iworks-license-gate' ),
			'english' => 'Brazil',
			'native'  => 'Brasil',
		),
	),
	'BSD' => array(
		'i18n'    => __( 'Bahamian Dollar', 'iworks-license-gate' ),
		'english' => 'Bahamian Dollar',
		'native'  => 'Bahamian Dollar',
		'country' => array(
			'i18n'    => __( 'Bahamas', 'iworks-license-gate' ),
			'english' => 'Bahamas',
			'native'  => 'Bahamas',
		),
	),
	'BTN' => array(
		'i18n'    => __( 'Ngultrum', 'iworks-license-gate' ),
		'english' => 'Ngultrum',
		'native'  => 'དངུལ་ཀྲམ',
		'country' => array(
			'i18n'    => __( 'Bhutan', 'iworks-license-gate' ),
			'english' => 'Bhutan',
			'native'  => 'འབྲུག',
		),
	),
	'BWP' => array(
		'i18n'    => __( 'Pula', 'iworks-license-gate' ),
		'english' => 'Pula',
		'native'  => 'Botswanan Pula',
		'country' => array(
			'i18n'    => __( 'Botswana', 'iworks-license-gate' ),
			'english' => 'Botswana',
			'native'  => 'Botswana',
		),
	),
	'BYN' => array(
		'i18n'    => __( 'Belarusian Ruble', 'iworks-license-gate' ),
		'english' => 'Belarusian Ruble',
		'native'  => 'беларускі рубель',
		'country' => array(
			'i18n'    => __( 'Belarus', 'iworks-license-gate' ),
			'english' => 'Belarus',
			'native'  => 'Беларусь',
		),
	),
	'BZD' => array(
		'i18n'    => __( 'Belize Dollar', 'iworks-license-gate' ),
		'english' => 'Belize Dollar',
		'native'  => 'Belize Dollar',
		'country' => array(
			'i18n'    => __( 'Belize', 'iworks-license-gate' ),
			'english' => 'Belize',
			'native'  => 'Belize',
		),
	),
	'CAD' => array(
		'i18n'    => __( 'Canadian Dollar', 'iworks-license-gate' ),
		'english' => 'Canadian Dollar',
		'native'  => 'Canadian Dollar',
		'country' => array(
			'i18n'    => __( 'Canada', 'iworks-license-gate' ),
			'english' => 'Canada',
			'native'  => 'Canada',
		),
	),
	'CDF' => array(
		'i18n'    => __( 'Congolese Franc', 'iworks-license-gate' ),
		'english' => 'Congolese Franc',
		'native'  => 'franc congolais',
		'country' => array(
			'i18n'    => __( 'Congo - Kinshasa', 'iworks-license-gate' ),
			'english' => 'Congo - Kinshasa',
			'native'  => 'Congo-Kinshasa',
		),
	),
	'CHE' => array(
		'i18n'    => __( 'WIR Euro', 'iworks-license-gate' ),
		'english' => 'WIR Euro',
		'native'  => 'WIR-Euro',
		'country' => array(
			'i18n'    => __( 'Switzerland', 'iworks-license-gate' ),
			'english' => 'Switzerland',
			'native'  => 'Schweiz',
		),
	),
	'CHF' => array(
		'i18n'    => __( 'Swiss Franc', 'iworks-license-gate' ),
		'english' => 'Swiss Franc',
		'native'  => 'Schweizer Franken',
		'country' => array(
			'i18n'    => __( 'Switzerland', 'iworks-license-gate' ),
			'english' => 'Switzerland',
			'native'  => 'Schweiz',
		),
	),
	'CHW' => array(
		'i18n'    => __( 'WIR Franc', 'iworks-license-gate' ),
		'english' => 'WIR Franc',
		'native'  => 'franc WIR',
		'country' => array(
			'i18n'    => __( 'Switzerland', 'iworks-license-gate' ),
			'english' => 'Switzerland',
			'native'  => 'Suisse',
		),
	),
	'CLF' => array(
		'i18n'    => __( 'Unidad de Fomento', 'iworks-license-gate' ),
		'english' => 'Unidad de Fomento',
		'native'  => 'unidad de fomento chilena',
		'country' => array(
			'i18n'    => __( 'Chile', 'iworks-license-gate' ),
			'english' => 'Chile',
			'native'  => 'Chile',
		),
	),
	'CLP' => array(
		'i18n'    => __( 'Chilean Peso', 'iworks-license-gate' ),
		'english' => 'Chilean Peso',
		'native'  => 'peso chileno',
		'country' => array(
			'i18n'    => __( 'Chile', 'iworks-license-gate' ),
			'english' => 'Chile',
			'native'  => 'Chile',
		),
	),
	'CNY' => array(
		'i18n'    => __( 'Yuan Renminbi', 'iworks-license-gate' ),
		'english' => 'Yuan Renminbi',
		'native'  => '人民币',
		'country' => array(
			'i18n'    => __( 'China', 'iworks-license-gate' ),
			'english' => 'China',
			'native'  => '中国',
		),
	),
	'COP' => array(
		'i18n'    => __( 'Colombian Peso', 'iworks-license-gate' ),
		'english' => 'Colombian Peso',
		'native'  => 'peso colombiano',
		'country' => array(
			'i18n'    => __( 'Colombia', 'iworks-license-gate' ),
			'english' => 'Colombia',
			'native'  => 'Colombia',
		),
	),
	'COU' => array(
		'i18n'    => __( 'Unidad de Valor Real', 'iworks-license-gate' ),
		'english' => 'Unidad de Valor Real',
		'native'  => 'unidad de valor real colombiana',
		'country' => array(
			'i18n'    => __( 'Colombia', 'iworks-license-gate' ),
			'english' => 'Colombia',
			'native'  => 'Colombia',
		),
	),
	'CRC' => array(
		'i18n'    => __( 'Costa Rican Colon', 'iworks-license-gate' ),
		'english' => 'Costa Rican Colon',
		'native'  => 'colón costarricense',
		'country' => array(
			'i18n'    => __( 'Costa Rica', 'iworks-license-gate' ),
			'english' => 'Costa Rica',
			'native'  => 'Costa Rica',
		),
	),
	'CUP' => array(
		'i18n'    => __( 'Cuban Peso', 'iworks-license-gate' ),
		'english' => 'Cuban Peso',
		'native'  => 'peso cubano',
		'country' => array(
			'i18n'    => __( 'Cuba', 'iworks-license-gate' ),
			'english' => 'Cuba',
			'native'  => 'Cuba',
		),
	),
	'CVE' => array(
		'i18n'    => __( 'Cabo Verde Escudo', 'iworks-license-gate' ),
		'english' => 'Cabo Verde Escudo',
		'native'  => 'Escudo cabo-verdiano',
		'country' => array(
			'i18n'    => __( 'Cape Verde', 'iworks-license-gate' ),
			'english' => 'Cape Verde',
			'native'  => 'Cabo Verde',
		),
	),
	'CZK' => array(
		'i18n'    => __( 'Czech Koruna', 'iworks-license-gate' ),
		'english' => 'Czech Koruna',
		'native'  => 'česká koruna',
		'country' => array(
			'i18n'    => __( 'Czechia', 'iworks-license-gate' ),
			'english' => 'Czechia',
			'native'  => 'Česko',
		),
	),
	'DJF' => array(
		'i18n'    => __( 'Djibouti Franc', 'iworks-license-gate' ),
		'english' => 'Djibouti Franc',
		'native'  => 'franc djiboutien',
		'country' => array(
			'i18n'    => __( 'Djibouti', 'iworks-license-gate' ),
			'english' => 'Djibouti',
			'native'  => 'Djibouti',
		),
	),
	'DKK' => array(
		'i18n'    => __( 'Danish Krone', 'iworks-license-gate' ),
		'english' => 'Danish Krone',
		'native'  => 'dansk krone',
		'country' => array(
			'i18n'    => __( 'Denmark', 'iworks-license-gate' ),
			'english' => 'Denmark',
			'native'  => 'Danmark',
		),
	),
	'DOP' => array(
		'i18n'    => __( 'Dominican Peso', 'iworks-license-gate' ),
		'english' => 'Dominican Peso',
		'native'  => 'peso dominicano',
		'country' => array(
			'i18n'    => __( 'Dominican Republic', 'iworks-license-gate' ),
			'english' => 'Dominican Republic',
			'native'  => 'República Dominicana',
		),
	),
	'DZD' => array(
		'i18n'    => __( 'Algerian Dinar', 'iworks-license-gate' ),
		'english' => 'Algerian Dinar',
		'native'  => 'دينار جزائري',
		'country' => array(
			'i18n'    => __( 'Algeria', 'iworks-license-gate' ),
			'english' => 'Algeria',
			'native'  => 'الجزائر',
		),
	),
	'EGP' => array(
		'i18n'    => __( 'Egyptian Pound', 'iworks-license-gate' ),
		'english' => 'Egyptian Pound',
		'native'  => 'جنيه مصري',
		'country' => array(
			'i18n'    => __( 'Egypt', 'iworks-license-gate' ),
			'english' => 'Egypt',
			'native'  => 'مصر',
		),
	),
	'ERN' => array(
		'i18n'    => __( 'Nakfa', 'iworks-license-gate' ),
		'english' => 'Nakfa',
		'native'  => 'ናቅፋ ኤርትራ',
		'country' => array(
			'i18n'    => __( 'Eritrea', 'iworks-license-gate' ),
			'english' => 'Eritrea',
			'native'  => 'ኤርትራ',
		),
	),
	'ETB' => array(
		'i18n'    => __( 'Ethiopian Birr', 'iworks-license-gate' ),
		'english' => 'Ethiopian Birr',
		'native'  => 'Ethiopian Birr',
		'country' => array(
			'i18n'    => __( 'Ethiopia', 'iworks-license-gate' ),
			'english' => 'Ethiopia',
			'native'  => 'ኢትዮጵያ',
		),
	),
	'EUR' => array(
		'i18n'    => __( 'Euro', 'iworks-license-gate' ),
		'english' => 'Euro',
		'native'  => 'Euro',
		'country' => array(
			'i18n'    => __( 'European Union', 'iworks-license-gate' ),
			'english' => 'European Union',
			'native'  => 'Europäische Union',
		),
	),
	'FJD' => array(
		'i18n'    => __( 'Fiji Dollar', 'iworks-license-gate' ),
		'english' => 'Fiji Dollar',
		'native'  => 'Fijian Dollar',
		'country' => array(
			'i18n'    => __( 'Fiji', 'iworks-license-gate' ),
			'english' => 'Fiji',
			'native'  => 'Fiji',
		),
	),
	'FKP' => array(
		'i18n'    => __( 'Falkland Islands Pound', 'iworks-license-gate' ),
		'english' => 'Falkland Islands Pound',
		'native'  => 'Falkland Islands Pound',
		'country' => array(
			'i18n'    => __( 'Falkland Islands', 'iworks-license-gate' ),
			'english' => 'Falkland Islands',
			'native'  => 'Falkland Islands',
		),
	),
	'GBP' => array(
		'i18n'    => __( 'Pound Sterling', 'iworks-license-gate' ),
		'english' => 'Pound Sterling',
		'native'  => 'British Pound',
		'country' => array(
			'i18n'    => __( 'United Kingdom', 'iworks-license-gate' ),
			'english' => 'United Kingdom',
			'native'  => 'United Kingdom',
		),
	),
	'GEL' => array(
		'i18n'    => __( 'Lari', 'iworks-license-gate' ),
		'english' => 'Lari',
		'native'  => 'ქართული ლარი',
		'country' => array(
			'i18n'    => __( 'Georgia', 'iworks-license-gate' ),
			'english' => 'Georgia',
			'native'  => 'საქართველო',
		),
	),
	'GHS' => array(
		'i18n'    => __( 'Ghana Cedi', 'iworks-license-gate' ),
		'english' => 'Ghana Cedi',
		'native'  => 'Ghanaian Cedi',
		'country' => array(
			'i18n'    => __( 'Ghana', 'iworks-license-gate' ),
			'english' => 'Ghana',
			'native'  => 'Ghana',
		),
	),
	'GIP' => array(
		'i18n'    => __( 'Gibraltar Pound', 'iworks-license-gate' ),
		'english' => 'Gibraltar Pound',
		'native'  => 'Gibraltar Pound',
		'country' => array(
			'i18n'    => __( 'Gibraltar', 'iworks-license-gate' ),
			'english' => 'Gibraltar',
			'native'  => 'Gibraltar',
		),
	),
	'GMD' => array(
		'i18n'    => __( 'Dalasi', 'iworks-license-gate' ),
		'english' => 'Dalasi',
		'native'  => 'Gambian Dalasi',
		'country' => array(
			'i18n'    => __( 'Gambia', 'iworks-license-gate' ),
			'english' => 'Gambia',
			'native'  => 'Gambia',
		),
	),
	'GNF' => array(
		'i18n'    => __( 'Guinean Franc', 'iworks-license-gate' ),
		'english' => 'Guinean Franc',
		'native'  => 'franc guinéen',
		'country' => array(
			'i18n'    => __( 'Guinea', 'iworks-license-gate' ),
			'english' => 'Guinea',
			'native'  => 'Guinée',
		),
	),
	'GTQ' => array(
		'i18n'    => __( 'Quetzal', 'iworks-license-gate' ),
		'english' => 'Quetzal',
		'native'  => 'quetzal guatemalteco',
		'country' => array(
			'i18n'    => __( 'Guatemala', 'iworks-license-gate' ),
			'english' => 'Guatemala',
			'native'  => 'Guatemala',
		),
	),
	'GYD' => array(
		'i18n'    => __( 'Guyana Dollar', 'iworks-license-gate' ),
		'english' => 'Guyana Dollar',
		'native'  => 'Guyanaese Dollar',
		'country' => array(
			'i18n'    => __( 'Guyana', 'iworks-license-gate' ),
			'english' => 'Guyana',
			'native'  => 'Guyana',
		),
	),
	'HKD' => array(
		'i18n'    => __( 'Hong Kong Dollar', 'iworks-license-gate' ),
		'english' => 'Hong Kong Dollar',
		'native'  => '港元',
		'country' => array(
			'i18n'    => __( 'Hong Kong SAR China', 'iworks-license-gate' ),
			'english' => 'Hong Kong SAR China',
			'native'  => '中国香港特别行政区',
		),
	),
	'HNL' => array(
		'i18n'    => __( 'Lempira', 'iworks-license-gate' ),
		'english' => 'Lempira',
		'native'  => 'lempira hondureño',
		'country' => array(
			'i18n'    => __( 'Honduras', 'iworks-license-gate' ),
			'english' => 'Honduras',
			'native'  => 'Honduras',
		),
	),
	'HTG' => array(
		'i18n'    => __( 'Gourde', 'iworks-license-gate' ),
		'english' => 'Gourde',
		'native'  => 'gourde haïtienne',
		'country' => array(
			'i18n'    => __( 'Haiti', 'iworks-license-gate' ),
			'english' => 'Haiti',
			'native'  => 'Haïti',
		),
	),
	'HUF' => array(
		'i18n'    => __( 'Forint', 'iworks-license-gate' ),
		'english' => 'Forint',
		'native'  => 'magyar forint',
		'country' => array(
			'i18n'    => __( 'Hungary', 'iworks-license-gate' ),
			'english' => 'Hungary',
			'native'  => 'Magyarország',
		),
	),
	'IDR' => array(
		'i18n'    => __( 'Rupiah', 'iworks-license-gate' ),
		'english' => 'Rupiah',
		'native'  => 'Rupiah Indonesia',
		'country' => array(
			'i18n'    => __( 'Indonesia', 'iworks-license-gate' ),
			'english' => 'Indonesia',
			'native'  => 'Indonesia',
		),
	),
	'ILS' => array(
		'i18n'    => __( 'New Israeli Sheqel', 'iworks-license-gate' ),
		'english' => 'New Israeli Sheqel',
		'native'  => 'שקל חדש',
		'country' => array(
			'i18n'    => __( 'Israel', 'iworks-license-gate' ),
			'english' => 'Israel',
			'native'  => 'ישראל',
		),
	),
	'INR' => array(
		'i18n'    => __( 'Indian Rupee', 'iworks-license-gate' ),
		'english' => 'Indian Rupee',
		'native'  => 'भारतीय रुपया',
		'country' => array(
			'i18n'    => __( 'India', 'iworks-license-gate' ),
			'english' => 'India',
			'native'  => 'भारत',
		),
	),
	'IQD' => array(
		'i18n'    => __( 'Iraqi Dinar', 'iworks-license-gate' ),
		'english' => 'Iraqi Dinar',
		'native'  => 'دينار عراقي',
		'country' => array(
			'i18n'    => __( 'Iraq', 'iworks-license-gate' ),
			'english' => 'Iraq',
			'native'  => 'العراق',
		),
	),
	'IRR' => array(
		'i18n'    => __( 'Iranian Rial', 'iworks-license-gate' ),
		'english' => 'Iranian Rial',
		'native'  => 'ریال ایران',
		'country' => array(
			'i18n'    => __( 'Iran', 'iworks-license-gate' ),
			'english' => 'Iran',
			'native'  => 'ایران',
		),
	),
	'ISK' => array(
		'i18n'    => __( 'Iceland Krona', 'iworks-license-gate' ),
		'english' => 'Iceland Krona',
		'native'  => 'íslensk króna',
		'country' => array(
			'i18n'    => __( 'Iceland', 'iworks-license-gate' ),
			'english' => 'Iceland',
			'native'  => 'Ísland',
		),
	),
	'JMD' => array(
		'i18n'    => __( 'Jamaican Dollar', 'iworks-license-gate' ),
		'english' => 'Jamaican Dollar',
		'native'  => 'Jamaican Dollar',
		'country' => array(
			'i18n'    => __( 'Jamaica', 'iworks-license-gate' ),
			'english' => 'Jamaica',
			'native'  => 'Jamaica',
		),
	),
	'JOD' => array(
		'i18n'    => __( 'Jordanian Dinar', 'iworks-license-gate' ),
		'english' => 'Jordanian Dinar',
		'native'  => 'دينار أردني',
		'country' => array(
			'i18n'    => __( 'Jordan', 'iworks-license-gate' ),
			'english' => 'Jordan',
			'native'  => 'الأردن',
		),
	),
	'JPY' => array(
		'i18n'    => __( 'Yen', 'iworks-license-gate' ),
		'english' => 'Yen',
		'native'  => '日本円',
		'country' => array(
			'i18n'    => __( 'Japan', 'iworks-license-gate' ),
			'english' => 'Japan',
			'native'  => '日本',
		),
	),
	'KES' => array(
		'i18n'    => __( 'Kenyan Shilling', 'iworks-license-gate' ),
		'english' => 'Kenyan Shilling',
		'native'  => 'Shilingi ya Kenya',
		'country' => array(
			'i18n'    => __( 'Kenya', 'iworks-license-gate' ),
			'english' => 'Kenya',
			'native'  => 'Kenya',
		),
	),
	'KGS' => array(
		'i18n'    => __( 'Som', 'iworks-license-gate' ),
		'english' => 'Som',
		'native'  => 'Кыргызстан сому',
		'country' => array(
			'i18n'    => __( 'Kyrgyzstan', 'iworks-license-gate' ),
			'english' => 'Kyrgyzstan',
			'native'  => 'Кыргызстан',
		),
	),
	'KHR' => array(
		'i18n'    => __( 'Riel', 'iworks-license-gate' ),
		'english' => 'Riel',
		'native'  => 'រៀល​កម្ពុជា',
		'country' => array(
			'i18n'    => __( 'Cambodia', 'iworks-license-gate' ),
			'english' => 'Cambodia',
			'native'  => 'កម្ពុជា',
		),
	),
	'KMF' => array(
		'i18n'    => __( 'Comorian Franc', 'iworks-license-gate' ),
		'english' => 'Comorian Franc',
		'native'  => 'franc comorien',
		'country' => array(
			'i18n'    => __( 'Comoros', 'iworks-license-gate' ),
			'english' => 'Comoros',
			'native'  => 'Comores',
		),
	),
	'KPW' => array(
		'i18n'    => __( 'North Korean Won', 'iworks-license-gate' ),
		'english' => 'North Korean Won',
		'native'  => '조선 민주주의 인민 공화국 원',
		'country' => array(
			'i18n'    => __( 'North Korea', 'iworks-license-gate' ),
			'english' => 'North Korea',
			'native'  => '북한',
		),
	),
	'KRW' => array(
		'i18n'    => __( 'Won', 'iworks-license-gate' ),
		'english' => 'Won',
		'native'  => '대한민국 원',
		'country' => array(
			'i18n'    => __( 'South Korea', 'iworks-license-gate' ),
			'english' => 'South Korea',
			'native'  => '대한민국',
		),
	),
	'KWD' => array(
		'i18n'    => __( 'Kuwaiti Dinar', 'iworks-license-gate' ),
		'english' => 'Kuwaiti Dinar',
		'native'  => 'دينار كويتي',
		'country' => array(
			'i18n'    => __( 'Kuwait', 'iworks-license-gate' ),
			'english' => 'Kuwait',
			'native'  => 'الكويت',
		),
	),
	'KYD' => array(
		'i18n'    => __( 'Cayman Islands Dollar', 'iworks-license-gate' ),
		'english' => 'Cayman Islands Dollar',
		'native'  => 'Cayman Islands Dollar',
		'country' => array(
			'i18n'    => __( 'Cayman Islands', 'iworks-license-gate' ),
			'english' => 'Cayman Islands',
			'native'  => 'Cayman Islands',
		),
	),
	'KZT' => array(
		'i18n'    => __( 'Tenge', 'iworks-license-gate' ),
		'english' => 'Tenge',
		'native'  => 'Қазақстан теңгесі',
		'country' => array(
			'i18n'    => __( 'Kazakhstan', 'iworks-license-gate' ),
			'english' => 'Kazakhstan',
			'native'  => 'Қазақстан',
		),
	),
	'LAK' => array(
		'i18n'    => __( 'Lao Kip', 'iworks-license-gate' ),
		'english' => 'Lao Kip',
		'native'  => 'ລາວ ກີບ',
		'country' => array(
			'i18n'    => __( 'Laos', 'iworks-license-gate' ),
			'english' => 'Laos',
			'native'  => 'ລາວ',
		),
	),
	'LBP' => array(
		'i18n'    => __( 'Lebanese Pound', 'iworks-license-gate' ),
		'english' => 'Lebanese Pound',
		'native'  => 'جنيه لبناني',
		'country' => array(
			'i18n'    => __( 'Lebanon', 'iworks-license-gate' ),
			'english' => 'Lebanon',
			'native'  => 'لبنان',
		),
	),
	'LKR' => array(
		'i18n'    => __( 'Sri Lanka Rupee', 'iworks-license-gate' ),
		'english' => 'Sri Lanka Rupee',
		'native'  => 'ශ්‍රී ලංකා රුපියල',
		'country' => array(
			'i18n'    => __( 'Sri Lanka', 'iworks-license-gate' ),
			'english' => 'Sri Lanka',
			'native'  => 'ශ්‍රී ලංකාව',
		),
	),
	'LRD' => array(
		'i18n'    => __( 'Liberian Dollar', 'iworks-license-gate' ),
		'english' => 'Liberian Dollar',
		'native'  => 'Liberian Dollar',
		'country' => array(
			'i18n'    => __( 'Liberia', 'iworks-license-gate' ),
			'english' => 'Liberia',
			'native'  => 'Liberia',
		),
	),
	'LSL' => array(
		'i18n'    => __( 'Loti', 'iworks-license-gate' ),
		'english' => 'Loti',
		'native'  => 'Lesotho Loti',
		'country' => array(
			'i18n'    => __( 'Lesotho', 'iworks-license-gate' ),
			'english' => 'Lesotho',
			'native'  => 'Lesotho',
		),
	),
	'LYD' => array(
		'i18n'    => __( 'Libyan Dinar', 'iworks-license-gate' ),
		'english' => 'Libyan Dinar',
		'native'  => 'دينار ليبي',
		'country' => array(
			'i18n'    => __( 'Libya', 'iworks-license-gate' ),
			'english' => 'Libya',
			'native'  => 'ليبيا',
		),
	),
	'MAD' => array(
		'i18n'    => __( 'Moroccan Dirham', 'iworks-license-gate' ),
		'english' => 'Moroccan Dirham',
		'native'  => 'درهم مغربي',
		'country' => array(
			'i18n'    => __( 'Morocco', 'iworks-license-gate' ),
			'english' => 'Morocco',
			'native'  => 'المغرب',
		),
	),
	'MDL' => array(
		'i18n'    => __( 'Moldovan Leu', 'iworks-license-gate' ),
		'english' => 'Moldovan Leu',
		'native'  => 'leu moldovenesc',
		'country' => array(
			'i18n'    => __( 'Moldova', 'iworks-license-gate' ),
			'english' => 'Moldova',
			'native'  => 'Republica Moldova',
		),
	),
	'MGA' => array(
		'i18n'    => __( 'Malagasy Ariary', 'iworks-license-gate' ),
		'english' => 'Malagasy Ariary',
		'native'  => 'Ariary',
		'country' => array(
			'i18n'    => __( 'Madagascar', 'iworks-license-gate' ),
			'english' => 'Madagascar',
			'native'  => 'Madagasikara',
		),
	),
	'MKD' => array(
		'i18n'    => __( 'Denar', 'iworks-license-gate' ),
		'english' => 'Denar',
		'native'  => 'Macedonian Denar',
		'country' => array(
			'i18n'    => __( 'North Macedonia', 'iworks-license-gate' ),
			'english' => 'North Macedonia',
			'native'  => 'Северна Македонија',
		),
	),
	'MMK' => array(
		'i18n'    => __( 'Kyat', 'iworks-license-gate' ),
		'english' => 'Kyat',
		'native'  => 'မြန်မာကျပ်',
		'country' => array(
			'i18n'    => __( 'Myanmar (Burma)', 'iworks-license-gate' ),
			'english' => 'Myanmar (Burma)',
			'native'  => 'မြန်မာ',
		),
	),
	'MNT' => array(
		'i18n'    => __( 'Tugrik', 'iworks-license-gate' ),
		'english' => 'Tugrik',
		'native'  => 'төгрөг',
		'country' => array(
			'i18n'    => __( 'Mongolia', 'iworks-license-gate' ),
			'english' => 'Mongolia',
			'native'  => 'Монгол',
		),
	),
	'MOP' => array(
		'i18n'    => __( 'Pataca', 'iworks-license-gate' ),
		'english' => 'Pataca',
		'native'  => '澳门币',
		'country' => array(
			'i18n'    => __( 'Macao SAR China', 'iworks-license-gate' ),
			'english' => 'Macao SAR China',
			'native'  => '中国澳门特别行政区',
		),
	),
	'MRU' => array(
		'i18n'    => __( 'Ouguiya', 'iworks-license-gate' ),
		'english' => 'Ouguiya',
		'native'  => 'أوقية موريتانية',
		'country' => array(
			'i18n'    => __( 'Mauritania', 'iworks-license-gate' ),
			'english' => 'Mauritania',
			'native'  => 'موريتانيا',
		),
	),
	'MUR' => array(
		'i18n'    => __( 'Mauritius Rupee', 'iworks-license-gate' ),
		'english' => 'Mauritius Rupee',
		'native'  => 'Mauritian Rupee',
		'country' => array(
			'i18n'    => __( 'Mauritius', 'iworks-license-gate' ),
			'english' => 'Mauritius',
			'native'  => 'Mauritius',
		),
	),
	'MVR' => array(
		'i18n'    => __( 'Rufiyaa', 'iworks-license-gate' ),
		'english' => 'Rufiyaa',
		'native'  => 'Maldivian Rufiyaa',
		'country' => array(
			'i18n'    => __( 'Maldives', 'iworks-license-gate' ),
			'english' => 'Maldives',
			'native'  => 'ދިވެހިރާއްޖެ',
		),
	),
	'MWK' => array(
		'i18n'    => __( 'Malawi Kwacha', 'iworks-license-gate' ),
		'english' => 'Malawi Kwacha',
		'native'  => 'Malawian Kwacha',
		'country' => array(
			'i18n'    => __( 'Malawi', 'iworks-license-gate' ),
			'english' => 'Malawi',
			'native'  => 'Malawi',
		),
	),
	'MXN' => array(
		'i18n'    => __( 'Mexican Peso', 'iworks-license-gate' ),
		'english' => 'Mexican Peso',
		'native'  => 'peso mexicano',
		'country' => array(
			'i18n'    => __( 'Mexico', 'iworks-license-gate' ),
			'english' => 'Mexico',
			'native'  => 'México',
		),
	),
	'MXV' => array(
		'i18n'    => __( 'Mexican Unidad de Inversion (UDI)', 'iworks-license-gate' ),
		'english' => 'Mexican Unidad de Inversion (UDI)',
		'native'  => 'unidad de inversión (UDI) mexicana',
		'country' => array(
			'i18n'    => __( 'Mexico', 'iworks-license-gate' ),
			'english' => 'Mexico',
			'native'  => 'México',
		),
	),
	'MYR' => array(
		'i18n'    => __( 'Malaysian Ringgit', 'iworks-license-gate' ),
		'english' => 'Malaysian Ringgit',
		'native'  => 'Ringgit Malaysia',
		'country' => array(
			'i18n'    => __( 'Malaysia', 'iworks-license-gate' ),
			'english' => 'Malaysia',
			'native'  => 'Malaysia',
		),
	),
	'MZN' => array(
		'i18n'    => __( 'Mozambique Metical', 'iworks-license-gate' ),
		'english' => 'Mozambique Metical',
		'native'  => 'Metical moçambicano',
		'country' => array(
			'i18n'    => __( 'Mozambique', 'iworks-license-gate' ),
			'english' => 'Mozambique',
			'native'  => 'Moçambique',
		),
	),
	'NAD' => array(
		'i18n'    => __( 'Namibia Dollar', 'iworks-license-gate' ),
		'english' => 'Namibia Dollar',
		'native'  => 'Namibian Dollar',
		'country' => array(
			'i18n'    => __( 'Namibia', 'iworks-license-gate' ),
			'english' => 'Namibia',
			'native'  => 'Namibia',
		),
	),
	'NGN' => array(
		'i18n'    => __( 'Naira', 'iworks-license-gate' ),
		'english' => 'Naira',
		'native'  => 'Nigerian Naira',
		'country' => array(
			'i18n'    => __( 'Nigeria', 'iworks-license-gate' ),
			'english' => 'Nigeria',
			'native'  => 'Nigeria',
		),
	),
	'NIO' => array(
		'i18n'    => __( 'Cordoba Oro', 'iworks-license-gate' ),
		'english' => 'Cordoba Oro',
		'native'  => 'córdoba nicaragüense',
		'country' => array(
			'i18n'    => __( 'Nicaragua', 'iworks-license-gate' ),
			'english' => 'Nicaragua',
			'native'  => 'Nicaragua',
		),
	),
	'NOK' => array(
		'i18n'    => __( 'Norwegian Krone', 'iworks-license-gate' ),
		'english' => 'Norwegian Krone',
		'native'  => 'norske kroner',
		'country' => array(
			'i18n'    => __( 'Norway', 'iworks-license-gate' ),
			'english' => 'Norway',
			'native'  => 'Norge',
		),
	),
	'NPR' => array(
		'i18n'    => __( 'Nepalese Rupee', 'iworks-license-gate' ),
		'english' => 'Nepalese Rupee',
		'native'  => 'नेपाली रूपैयाँ',
		'country' => array(
			'i18n'    => __( 'Nepal', 'iworks-license-gate' ),
			'english' => 'Nepal',
			'native'  => 'नेपाल',
		),
	),
	'NZD' => array(
		'i18n'    => __( 'New Zealand Dollar', 'iworks-license-gate' ),
		'english' => 'New Zealand Dollar',
		'native'  => 'New Zealand Dollar',
		'country' => array(
			'i18n'    => __( 'New Zealand', 'iworks-license-gate' ),
			'english' => 'New Zealand',
			'native'  => 'New Zealand',
		),
	),
	'OMR' => array(
		'i18n'    => __( 'Rial Omani', 'iworks-license-gate' ),
		'english' => 'Rial Omani',
		'native'  => 'ريال عماني',
		'country' => array(
			'i18n'    => __( 'Oman', 'iworks-license-gate' ),
			'english' => 'Oman',
			'native'  => 'عُمان',
		),
	),
	'PAB' => array(
		'i18n'    => __( 'Balboa', 'iworks-license-gate' ),
		'english' => 'Balboa',
		'native'  => 'balboa panameño',
		'country' => array(
			'i18n'    => __( 'Panama', 'iworks-license-gate' ),
			'english' => 'Panama',
			'native'  => 'Panamá',
		),
	),
	'PEN' => array(
		'i18n'    => __( 'Sol', 'iworks-license-gate' ),
		'english' => 'Sol',
		'native'  => 'sol peruano',
		'country' => array(
			'i18n'    => __( 'Peru', 'iworks-license-gate' ),
			'english' => 'Peru',
			'native'  => 'Perú',
		),
	),
	'PGK' => array(
		'i18n'    => __( 'Kina', 'iworks-license-gate' ),
		'english' => 'Kina',
		'native'  => 'Papua New Guinean Kina',
		'country' => array(
			'i18n'    => __( 'Papua New Guinea', 'iworks-license-gate' ),
			'english' => 'Papua New Guinea',
			'native'  => 'Papua New Guinea',
		),
	),
	'PHP' => array(
		'i18n'    => __( 'Philippine Peso', 'iworks-license-gate' ),
		'english' => 'Philippine Peso',
		'native'  => 'Piso ng Pilipinas',
		'country' => array(
			'i18n'    => __( 'Philippines', 'iworks-license-gate' ),
			'english' => 'Philippines',
			'native'  => 'Philippines',
		),
	),
	'PKR' => array(
		'i18n'    => __( 'Pakistan Rupee', 'iworks-license-gate' ),
		'english' => 'Pakistan Rupee',
		'native'  => 'پاکستانی روپیہ',
		'country' => array(
			'i18n'    => __( 'Pakistan', 'iworks-license-gate' ),
			'english' => 'Pakistan',
			'native'  => 'پاکستان',
		),
	),
	'PLN' => array(
		'i18n'    => __( 'Zloty', 'iworks-license-gate' ),
		'english' => 'Zloty',
		'native'  => 'złoty polski',
		'country' => array(
			'i18n'    => __( 'Poland', 'iworks-license-gate' ),
			'english' => 'Poland',
			'native'  => 'Polska',
		),
	),
	'PYG' => array(
		'i18n'    => __( 'Guarani', 'iworks-license-gate' ),
		'english' => 'Guarani',
		'native'  => 'guaraní paraguayo',
		'country' => array(
			'i18n'    => __( 'Paraguay', 'iworks-license-gate' ),
			'english' => 'Paraguay',
			'native'  => 'Paraguay',
		),
	),
	'QAR' => array(
		'i18n'    => __( 'Qatari Rial', 'iworks-license-gate' ),
		'english' => 'Qatari Rial',
		'native'  => 'ريال قطري',
		'country' => array(
			'i18n'    => __( 'Qatar', 'iworks-license-gate' ),
			'english' => 'Qatar',
			'native'  => 'قطر',
		),
	),
	'RON' => array(
		'i18n'    => __( 'Romanian Leu', 'iworks-license-gate' ),
		'english' => 'Romanian Leu',
		'native'  => 'leu românesc',
		'country' => array(
			'i18n'    => __( 'Romania', 'iworks-license-gate' ),
			'english' => 'Romania',
			'native'  => 'România',
		),
	),
	'RSD' => array(
		'i18n'    => __( 'Serbian Dinar', 'iworks-license-gate' ),
		'english' => 'Serbian Dinar',
		'native'  => 'Српски динар',
		'country' => array(
			'i18n'    => __( 'Serbia', 'iworks-license-gate' ),
			'english' => 'Serbia',
			'native'  => 'Србија',
		),
	),
	'RUB' => array(
		'i18n'    => __( 'Russian Ruble', 'iworks-license-gate' ),
		'english' => 'Russian Ruble',
		'native'  => 'Российский рубль',
		'country' => array(
			'i18n'    => __( 'Russia', 'iworks-license-gate' ),
			'english' => 'Russia',
			'native'  => 'Россия',
		),
	),
	'RWF' => array(
		'i18n'    => __( 'Rwanda Franc', 'iworks-license-gate' ),
		'english' => 'Rwanda Franc',
		'native'  => 'RWF',
		'country' => array(
			'i18n'    => __( 'Rwanda', 'iworks-license-gate' ),
			'english' => 'Rwanda',
			'native'  => 'U Rwanda',
		),
	),
	'SAR' => array(
		'i18n'    => __( 'Saudi Riyal', 'iworks-license-gate' ),
		'english' => 'Saudi Riyal',
		'native'  => 'ريال سعودي',
		'country' => array(
			'i18n'    => __( 'Saudi Arabia', 'iworks-license-gate' ),
			'english' => 'Saudi Arabia',
			'native'  => 'المملكة العربية السعودية',
		),
	),
	'SBD' => array(
		'i18n'    => __( 'Solomon Islands Dollar', 'iworks-license-gate' ),
		'english' => 'Solomon Islands Dollar',
		'native'  => 'Solomon Islands Dollar',
		'country' => array(
			'i18n'    => __( 'Solomon Islands', 'iworks-license-gate' ),
			'english' => 'Solomon Islands',
			'native'  => 'Solomon Islands',
		),
	),
	'SCR' => array(
		'i18n'    => __( 'Seychelles Rupee', 'iworks-license-gate' ),
		'english' => 'Seychelles Rupee',
		'native'  => 'Seychellois Rupee',
		'country' => array(
			'i18n'    => __( 'Seychelles', 'iworks-license-gate' ),
			'english' => 'Seychelles',
			'native'  => 'Seychelles',
		),
	),
	'SDG' => array(
		'i18n'    => __( 'Sudanese Pound', 'iworks-license-gate' ),
		'english' => 'Sudanese Pound',
		'native'  => 'جنيه سوداني',
		'country' => array(
			'i18n'    => __( 'Sudan', 'iworks-license-gate' ),
			'english' => 'Sudan',
			'native'  => 'السودان',
		),
	),
	'SEK' => array(
		'i18n'    => __( 'Swedish Krona', 'iworks-license-gate' ),
		'english' => 'Swedish Krona',
		'native'  => 'svensk krona',
		'country' => array(
			'i18n'    => __( 'Sweden', 'iworks-license-gate' ),
			'english' => 'Sweden',
			'native'  => 'Sverige',
		),
	),
	'SGD' => array(
		'i18n'    => __( 'Singapore Dollar', 'iworks-license-gate' ),
		'english' => 'Singapore Dollar',
		'native'  => 'Singapore Dollar',
		'country' => array(
			'i18n'    => __( 'Singapore', 'iworks-license-gate' ),
			'english' => 'Singapore',
			'native'  => 'Singapore',
		),
	),
	'SHP' => array(
		'i18n'    => __( 'Saint Helena Pound', 'iworks-license-gate' ),
		'english' => 'Saint Helena Pound',
		'native'  => 'St. Helena Pound',
		'country' => array(
			'i18n'    => __( 'St. Helena', 'iworks-license-gate' ),
			'english' => 'St. Helena',
			'native'  => 'St. Helena',
		),
	),
	'SLE' => array(
		'i18n'    => __( 'Leone', 'iworks-license-gate' ),
		'english' => 'Leone',
		'native'  => 'Sierra Leonean Leone',
		'country' => array(
			'i18n'    => __( 'Sierra Leone', 'iworks-license-gate' ),
			'english' => 'Sierra Leone',
			'native'  => 'Sierra Leone',
		),
	),
	'SOS' => array(
		'i18n'    => __( 'Somali Shilling', 'iworks-license-gate' ),
		'english' => 'Somali Shilling',
		'native'  => 'Shilin soomaali',
		'country' => array(
			'i18n'    => __( 'Somalia', 'iworks-license-gate' ),
			'english' => 'Somalia',
			'native'  => 'Soomaaliya',
		),
	),
	'SRD' => array(
		'i18n'    => __( 'Surinam Dollar', 'iworks-license-gate' ),
		'english' => 'Surinam Dollar',
		'native'  => 'Surinaamse dollar',
		'country' => array(
			'i18n'    => __( 'Suriname', 'iworks-license-gate' ),
			'english' => 'Suriname',
			'native'  => 'Suriname',
		),
	),
	'SSP' => array(
		'i18n'    => __( 'South Sudanese Pound', 'iworks-license-gate' ),
		'english' => 'South Sudanese Pound',
		'native'  => 'South Sudanese Pound',
		'country' => array(
			'i18n'    => __( 'South Sudan', 'iworks-license-gate' ),
			'english' => 'South Sudan',
			'native'  => 'South Sudan',
		),
	),
	'STN' => array(
		'i18n'    => __( 'Dobra', 'iworks-license-gate' ),
		'english' => 'Dobra',
		'native'  => 'Dobra',
		'country' => array(
			'i18n'    => __( 'São Tomé & Príncipe', 'iworks-license-gate' ),
			'english' => 'São Tomé & Príncipe',
			'native'  => 'São Tomé e Príncipe',
		),
	),
	'SVC' => array(
		'i18n'    => __( 'El Salvador Colon', 'iworks-license-gate' ),
		'english' => 'El Salvador Colon',
		'native'  => 'colón salvadoreño',
		'country' => array(
			'i18n'    => __( 'El Salvador', 'iworks-license-gate' ),
			'english' => 'El Salvador',
			'native'  => 'El Salvador',
		),
	),
	'SYP' => array(
		'i18n'    => __( 'Syrian Pound', 'iworks-license-gate' ),
		'english' => 'Syrian Pound',
		'native'  => 'ليرة سورية',
		'country' => array(
			'i18n'    => __( 'Syria', 'iworks-license-gate' ),
			'english' => 'Syria',
			'native'  => 'سوريا',
		),
	),
	'SZL' => array(
		'i18n'    => __( 'Lilangeni', 'iworks-license-gate' ),
		'english' => 'Lilangeni',
		'native'  => 'Swazi Lilangeni',
		'country' => array(
			'i18n'    => __( 'Eswatini', 'iworks-license-gate' ),
			'english' => 'Eswatini',
			'native'  => 'Eswatini',
		),
	),
	'THB' => array(
		'i18n'    => __( 'Baht', 'iworks-license-gate' ),
		'english' => 'Baht',
		'native'  => 'บาทไทย',
		'country' => array(
			'i18n'    => __( 'Thailand', 'iworks-license-gate' ),
			'english' => 'Thailand',
			'native'  => 'ไทย',
		),
	),
	'TJS' => array(
		'i18n'    => __( 'Somoni', 'iworks-license-gate' ),
		'english' => 'Somoni',
		'native'  => 'Tajikistani Somoni',
		'country' => array(
			'i18n'    => __( 'Tajikistan', 'iworks-license-gate' ),
			'english' => 'Tajikistan',
			'native'  => 'Тоҷикистон',
		),
	),
	'TMT' => array(
		'i18n'    => __( 'Turkmenistan New Manat', 'iworks-license-gate' ),
		'english' => 'Turkmenistan New Manat',
		'native'  => 'Turkmenistani Manat',
		'country' => array(
			'i18n'    => __( 'Turkmenistan', 'iworks-license-gate' ),
			'english' => 'Turkmenistan',
			'native'  => 'Türkmenistan',
		),
	),
	'TND' => array(
		'i18n'    => __( 'Tunisian Dinar', 'iworks-license-gate' ),
		'english' => 'Tunisian Dinar',
		'native'  => 'دينار تونسي',
		'country' => array(
			'i18n'    => __( 'Tunisia', 'iworks-license-gate' ),
			'english' => 'Tunisia',
			'native'  => 'تونس',
		),
	),
	'TOP' => array(
		'i18n'    => __( 'Pa’anga', 'iworks-license-gate' ),
		'english' => 'Pa’anga',
		'native'  => 'Paʻanga fakatonga',
		'country' => array(
			'i18n'    => __( 'Tonga', 'iworks-license-gate' ),
			'english' => 'Tonga',
			'native'  => 'Tonga',
		),
	),
	'TRY' => array(
		'i18n'    => __( 'Turkish Lira', 'iworks-license-gate' ),
		'english' => 'Turkish Lira',
		'native'  => 'Türk Lirası',
		'country' => array(
			'i18n'    => __( 'Turkey', 'iworks-license-gate' ),
			'english' => 'Turkey',
			'native'  => 'Türkiye',
		),
	),
	'TTD' => array(
		'i18n'    => __( 'Trinidad and Tobago Dollar', 'iworks-license-gate' ),
		'english' => 'Trinidad and Tobago Dollar',
		'native'  => 'Trinidad & Tobago Dollar',
		'country' => array(
			'i18n'    => __( 'Trinidad & Tobago', 'iworks-license-gate' ),
			'english' => 'Trinidad & Tobago',
			'native'  => 'Trinidad & Tobago',
		),
	),
	'TWD' => array(
		'i18n'    => __( 'New Taiwan Dollar', 'iworks-license-gate' ),
		'english' => 'New Taiwan Dollar',
		'native'  => '新台币',
		'country' => array(
			'i18n'    => __( 'Taiwan', 'iworks-license-gate' ),
			'english' => 'Taiwan',
			'native'  => '台湾',
		),
	),
	'TZS' => array(
		'i18n'    => __( 'Tanzanian Shilling', 'iworks-license-gate' ),
		'english' => 'Tanzanian Shilling',
		'native'  => 'Shilingi ya Tanzania',
		'country' => array(
			'i18n'    => __( 'Tanzania', 'iworks-license-gate' ),
			'english' => 'Tanzania',
			'native'  => 'Tanzania',
		),
	),
	'UAH' => array(
		'i18n'    => __( 'Hryvnia', 'iworks-license-gate' ),
		'english' => 'Hryvnia',
		'native'  => 'українська гривня',
		'country' => array(
			'i18n'    => __( 'Ukraine', 'iworks-license-gate' ),
			'english' => 'Ukraine',
			'native'  => 'Україна',
		),
	),
	'UGX' => array(
		'i18n'    => __( 'Uganda Shilling', 'iworks-license-gate' ),
		'english' => 'Uganda Shilling',
		'native'  => 'Shilingi ya Uganda',
		'country' => array(
			'i18n'    => __( 'Uganda', 'iworks-license-gate' ),
			'english' => 'Uganda',
			'native'  => 'Uganda',
		),
	),
	'USD' => array(
		'i18n'    => __( 'US Dollar', 'iworks-license-gate' ),
		'english' => 'US Dollar',
		'native'  => 'US Dollar',
		'country' => array(
			'i18n'    => __( 'United States', 'iworks-license-gate' ),
			'english' => 'United States',
			'native'  => 'United States',
		),
	),
	'USN' => array(
		'i18n'    => __( 'US Dollar (Next day)', 'iworks-license-gate' ),
		'english' => 'US Dollar (Next day)',
		'native'  => 'US Dollar (Next day)',
		'country' => array(
			'i18n'    => __( 'United States', 'iworks-license-gate' ),
			'english' => 'United States',
			'native'  => 'United States',
		),
	),
	'UYI' => array(
		'i18n'    => __( 'Uruguay Peso en Unidades Indexadas (UI)', 'iworks-license-gate' ),
		'english' => 'Uruguay Peso en Unidades Indexadas (UI)',
		'native'  => 'Peso uruguayo en unidades indexadas',
		'country' => array(
			'i18n'    => __( 'Uruguay', 'iworks-license-gate' ),
			'english' => 'Uruguay',
			'native'  => 'Uruguay',
		),
	),
	'UYU' => array(
		'i18n'    => __( 'Peso Uruguayo', 'iworks-license-gate' ),
		'english' => 'Peso Uruguayo',
		'native'  => 'peso uruguayo',
		'country' => array(
			'i18n'    => __( 'Uruguay', 'iworks-license-gate' ),
			'english' => 'Uruguay',
			'native'  => 'Uruguay',
		),
	),
	'UYW' => array(
		'i18n'    => __( 'Unidad Previsional', 'iworks-license-gate' ),
		'english' => 'Unidad Previsional',
		'native'  => 'Unidad previsional',
		'country' => array(
			'i18n'    => __( 'Uruguay', 'iworks-license-gate' ),
			'english' => 'Uruguay',
			'native'  => 'Uruguay',
		),
	),
	'UZS' => array(
		'i18n'    => __( 'Uzbekistan Sum', 'iworks-license-gate' ),
		'english' => 'Uzbekistan Sum',
		'native'  => 'O‘zbekiston so‘mi',
		'country' => array(
			'i18n'    => __( 'Uzbekistan', 'iworks-license-gate' ),
			'english' => 'Uzbekistan',
			'native'  => 'Oʻzbekiston',
		),
	),
	'VED' => array(
		'i18n'    => __( 'Bolívar Soberano', 'iworks-license-gate' ),
		'english' => 'Bolívar Soberano',
		'native'  => 'Bolívar soberano',
		'country' => array(
			'i18n'    => __( 'Venezuela', 'iworks-license-gate' ),
			'english' => 'Venezuela',
			'native'  => 'Venezuela',
		),
	),
	'VES' => array(
		'i18n'    => __( 'Bolívar Soberano', 'iworks-license-gate' ),
		'english' => 'Bolívar Soberano',
		'native'  => 'Bolívar soberano',
		'country' => array(
			'i18n'    => __( 'Venezuela', 'iworks-license-gate' ),
			'english' => 'Venezuela',
			'native'  => 'Venezuela',
		),
	),
	'VND' => array(
		'i18n'    => __( 'Dong', 'iworks-license-gate' ),
		'english' => 'Dong',
		'native'  => 'Đồng Việt Nam',
		'country' => array(
			'i18n'    => __( 'Vietnam', 'iworks-license-gate' ),
			'english' => 'Vietnam',
			'native'  => 'Việt Nam',
		),
	),
	'VUV' => array(
		'i18n'    => __( 'Vatu', 'iworks-license-gate' ),
		'english' => 'Vatu',
		'native'  => 'Vanuatu Vatu',
		'country' => array(
			'i18n'    => __( 'Vanuatu', 'iworks-license-gate' ),
			'english' => 'Vanuatu',
			'native'  => 'Vanuatu',
		),
	),
	'WST' => array(
		'i18n'    => __( 'Tala', 'iworks-license-gate' ),
		'english' => 'Tala',
		'native'  => 'Samoan Tala',
		'country' => array(
			'i18n'    => __( 'Samoa', 'iworks-license-gate' ),
			'english' => 'Samoa',
			'native'  => 'Samoa',
		),
	),
	'XAF' => array(
		'i18n'    => __( 'CFA Franc BEAC', 'iworks-license-gate' ),
		'english' => 'CFA Franc BEAC',
		'native'  => 'franc CFA (BEAC)',
		'country' => array(
			'i18n'    => __( 'Gabon', 'iworks-license-gate' ),
			'english' => 'Gabon',
			'native'  => 'Gabon',
		),
	),
	'XAG' => array(
		'i18n'    => __( 'Silver', 'iworks-license-gate' ),
		'english' => 'Silver',
		'native'  => 'Silver',
		'country' => array(
			'i18n'    => __( 'International', 'iworks-license-gate' ),
			'english' => 'International',
			'native'  => 'International',
		),
	),
	'XAU' => array(
		'i18n'    => __( 'Gold', 'iworks-license-gate' ),
		'english' => 'Gold',
		'native'  => 'Gold',
		'country' => array(
			'i18n'    => __( 'International', 'iworks-license-gate' ),
			'english' => 'International',
			'native'  => 'International',
		),
	),
	'XBA' => array(
		'i18n'    => __( 'European Composite Unit', 'iworks-license-gate' ),
		'english' => 'European Composite Unit',
		'native'  => 'European Composite Unit',
		'country' => array(
			'i18n'    => __( 'International', 'iworks-license-gate' ),
			'english' => 'International',
			'native'  => 'International',
		),
	),
	'XBB' => array(
		'i18n'    => __( 'European Monetary Unit', 'iworks-license-gate' ),
		'english' => 'European Monetary Unit',
		'native'  => 'European Monetary Unit',
		'country' => array(
			'i18n'    => __( 'International', 'iworks-license-gate' ),
			'english' => 'International',
			'native'  => 'International',
		),
	),
	'XBC' => array(
		'i18n'    => __( 'European Unit of Account', 'iworks-license-gate' ),
		'english' => 'European Unit of Account',
		'native'  => 'European Unit of Account',
		'country' => array(
			'i18n'    => __( 'International', 'iworks-license-gate' ),
			'english' => 'International',
			'native'  => 'International',
		),
	),
	'XBD' => array(
		'i18n'    => __( 'Bond Markets Unit European Unit of Account 17 (E.U.A.-17)', 'iworks-license-gate' ),
		'english' => 'Bond Markets Unit European Unit of Account 17 (E.U.A.-17)',
		'native'  => 'European Unit of Account',
		'country' => array(
			'i18n'    => __( '957', 'iworks-license-gate' ),
			'english' => '957',
			'native'  => '957',
		),
	),
	'XCD' => array(
		'i18n'    => __( 'East Caribbean Dollar', 'iworks-license-gate' ),
		'english' => 'East Caribbean Dollar',
		'native'  => 'East Caribbean Dollar',
		'country' => array(
			'i18n'    => __( 'St. Vincent & Grenadines', 'iworks-license-gate' ),
			'english' => 'St. Vincent & Grenadines',
			'native'  => 'St. Vincent & Grenadines',
		),
	),
	'XCG' => array(
		'i18n'    => __( 'Caribbean Guilder', 'iworks-license-gate' ),
		'english' => 'Caribbean Guilder',
		'native'  => 'Caribische gulden',
		'country' => array(
			'i18n'    => __( 'Sint Maarten', 'iworks-license-gate' ),
			'english' => 'Sint Maarten',
			'native'  => 'Sint Maarten',
		),
	),
	'XDR' => array(
		'i18n'    => __( 'SDR (Special Drawing Right)', 'iworks-license-gate' ),
		'english' => 'SDR (Special Drawing Right)',
		'native'  => 'Special Drawing Rights',
		'country' => array(
			'i18n'    => __( 'International Monetary Fund', 'iworks-license-gate' ),
			'english' => 'International Monetary Fund',
			'native'  => 'International Monetary Fund',
		),
	),
	'XOF' => array(
		'i18n'    => __( 'CFA Franc BCEAO', 'iworks-license-gate' ),
		'english' => 'CFA Franc BCEAO',
		'native'  => 'franc CFA (BCEAO)',
		'country' => array(
			'i18n'    => __( 'Togo', 'iworks-license-gate' ),
			'english' => 'Togo',
			'native'  => 'Togo',
		),
	),
	'XPD' => array(
		'i18n'    => __( 'Palladium', 'iworks-license-gate' ),
		'english' => 'Palladium',
		'native'  => 'Palladium',
		'country' => array(
			'i18n'    => __( '962', 'iworks-license-gate' ),
			'english' => '962',
			'native'  => '962',
		),
	),
	'XPF' => array(
		'i18n'    => __( 'CFP Franc', 'iworks-license-gate' ),
		'english' => 'CFP Franc',
		'native'  => 'franc CFP',
		'country' => array(
			'i18n'    => __( 'French Polynesia', 'iworks-license-gate' ),
			'english' => 'French Polynesia',
			'native'  => 'Polynésie française',
		),
	),
	'XPT' => array(
		'i18n'    => __( 'Platinum', 'iworks-license-gate' ),
		'english' => 'Platinum',
		'native'  => 'Platinum',
		'country' => array(
			'i18n'    => __( 'International', 'iworks-license-gate' ),
			'english' => 'International',
			'native'  => 'International',
		),
	),
	'XSU' => array(
		'i18n'    => __( 'Sucre', 'iworks-license-gate' ),
		'english' => 'Sucre',
		'native'  => 'Sucre',
		'country' => array(
			'i18n'    => __( 'Sistema Unitario de Compensación Regional de Pagos "Sucre"', 'iworks-license-gate' ),
			'english' => 'Sistema Unitario de Compensación Regional de Pagos "Sucre"',
			'native'  => 'Sistema Unitario de Compensación Regional de Pagos "Sucre"',
		),
	),
	'XTS' => array(
		'i18n'    => __( 'Testing Currency Code', 'iworks-license-gate' ),
		'english' => 'Testing Currency Code',
		'native'  => 'Testing Currency Code',
		'country' => array(
			'i18n'    => __( 'International', 'iworks-license-gate' ),
			'english' => 'International',
			'native'  => 'International',
		),
	),
	'XUA' => array(
		'i18n'    => __( 'ADB Unit of Account', 'iworks-license-gate' ),
		'english' => 'ADB Unit of Account',
		'native'  => 'ADB Unit of Account',
		'country' => array(
			'i18n'    => __( 'African Development Bank Group', 'iworks-license-gate' ),
			'english' => 'African Development Bank Group',
			'native'  => 'African Development Bank Group',
		),
	),
	'XXX' => array(
		'i18n'    => __( 'No Currency', 'iworks-license-gate' ),
		'english' => 'No Currency',
		'native'  => 'No Currency',
		'country' => array(
			'i18n'    => __( 'International', 'iworks-license-gate' ),
			'english' => 'International',
			'native'  => 'International',
		),
	),
	'YER' => array(
		'i18n'    => __( 'Yemeni Rial', 'iworks-license-gate' ),
		'english' => 'Yemeni Rial',
		'native'  => 'ريال يمني',
		'country' => array(
			'i18n'    => __( 'Yemen', 'iworks-license-gate' ),
			'english' => 'Yemen',
			'native'  => 'اليمن',
		),
	),
	'ZAR' => array(
		'i18n'    => __( 'Rand', 'iworks-license-gate' ),
		'english' => 'Rand',
		'native'  => 'Suid-Afrikaanse rand',
		'country' => array(
			'i18n'    => __( 'South Africa', 'iworks-license-gate' ),
			'english' => 'South Africa',
			'native'  => 'Suid-Afrika',
		),
	),
	'ZMW' => array(
		'i18n'    => __( 'Zambian Kwacha', 'iworks-license-gate' ),
		'english' => 'Zambian Kwacha',
		'native'  => 'Zambian Kwacha',
		'country' => array(
			'i18n'    => __( 'Zambia', 'iworks-license-gate' ),
			'english' => 'Zambia',
			'native'  => 'Zambia',
		),
	),
	'ZWG' => array(
		'i18n'    => __( 'Zimbabwe Gold', 'iworks-license-gate' ),
		'english' => 'Zimbabwe Gold',
		'native'  => 'Zimbabwe Gold',
		'country' => array(
			'i18n'    => __( 'Zimbabwe', 'iworks-license-gate' ),
			'english' => 'Zimbabwe',
			'native'  => 'Zimbabwe',
		),
	),
);
