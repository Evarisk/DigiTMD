<?php
/* Copyright (C) 2026 EVARISK <technique@evarisk.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    core/tpl/dolitmd_tmd_public_request.tpl.php
 * \ingroup dolitmd
 * \brief   Public form of a DGD request: the requester, the request (kind, site, number), the addresses (shipper and
 *          consignee), the products (one line per reference) and their safety data sheets, the pallets, the pictures. The fields
 *          a line or a choice does not need are hidden by js/modules/publicrequest.js. Unavailable: a word and the
 *          address to write to
 *
 * Rendered by public/tmd/request.php (inherits its scope).
 * Expects: $available, $request, $values, $errors, $countries, $contact, $conf, $langs, $mysoc
 */

// Logo of the company, as on the tracking page; its name when the logo is missing on the disk
$logoFile = '';
$logoDir  = $conf->mycompany->multidir_output[$conf->entity] ?? ($conf->mycompany->dir_output ?? '');
foreach ([!empty($mysoc->logo_small) ? 'logos/thumbs/' . $mysoc->logo_small : '', !empty($mysoc->logo) ? 'logos/' . $mysoc->logo : ''] as $candidate) {
    if ($candidate !== '' && $logoDir !== '' && is_file($logoDir . '/' . $candidate)) {
        $logoFile = $candidate;
        break;
    }
}
$companyName = (string) ($mysoc->name ?? '');
$entityId    = (int) $conf->entity;
$accept      = '.' . implode(',.', TmdPublicRequest::FILE_EXTENSIONS);
$limits      = TmdPublicRequest::uploadLimits(); // Checked by the browser before sending: beyond, PHP drops the whole form

// Message of a field in error, under it
$err = static function (string $key) use ($errors): string {
    return !empty($errors[$key]) ? '<span class="dolitmd-request__error" role="alert">' . dol_escape_htmltag($errors[$key]) . '</span>' : '';
};
$bad = static function (string $key) use ($errors): string {
    return !empty($errors[$key]) ? ' is-invalid' : '';
};
$val = static function (string $key) use ($values): string {
    return dol_escape_htmltag((string) ($values[$key] ?? ''));
};
$label = static function (string $key, bool $required = false) use ($langs): string {
    return '<span class="dolitmd-request__label">' . $langs->trans($key) . ($required ? ' <em>*</em>' : '') . '</span>';
};
$options = static function (array $codes, string $prefix, string $selected, bool $choose = true) use ($langs): string {
    $out = $choose ? '<option value="">' . $langs->trans('TmdPublicRequestChoose') . '</option>' : '';
    foreach ($codes as $code) {
        $out .= '<option value="' . $code . '"' . ($selected === $code ? ' selected' : '') . '>' . $langs->trans($prefix . $code) . '</option>';
    }
    return $out;
};

// An address typed: shipper or consignee. The addresses already used in this browser offered above it
$partyBlock = static function (string $party) use ($values, $countries, $langs, $err, $bad, $label): string {
    $p    = $values[$party];
    $name = static function (string $field) use ($party): string {
        return $party . '[' . $field . ']';
    };
    $value = static function (string $field) use ($p): string {
        return dol_escape_htmltag((string) ($p[$field] ?? ''));
    };
    $country = '<option value="">' . $langs->trans('TmdPublicRequestChoose') . '</option>';
    foreach ($countries as $countryId => $countryLabel) {
        $country .= '<option value="' . (int) $countryId . '"' . ((int) $p['country'] === (int) $countryId ? ' selected' : '') . '>' . dol_escape_htmltag($countryLabel) . '</option>';
    }
    $out  = '<div class="dolitmd-request__party" data-party="' . $party . '">';
    $out .= '<div class="dolitmd-request__party-head"><span class="dolitmd-request__party-title">' . $langs->trans($party === 'shipper' ? 'TmdPublicRequestShipper' : 'TmdPublicRequestConsignee') . '</span>';
    $out .= '<select class="dolitmd-request__book" data-address-book hidden><option value="">' . $langs->trans('TmdPublicRequestAddressBook') . '</option></select></div>';
    $out .= '<div class="dolitmd-request__grid">';
    $out .= '<label class="dolitmd-request__field dolitmd-request__field--full' . $bad($party . '_name') . '">' . $label('TmdPublicRequestCompanyName', true);
    $out .= '<input type="text" name="' . $name('name') . '" value="' . $value('name') . '" maxlength="128" required data-party-field="name">' . $err($party . '_name') . '</label>';
    $out .= '<label class="dolitmd-request__field dolitmd-request__field--full' . $bad($party . '_address') . '">' . $label('TmdPublicRequestAddress', true);
    $out .= '<input type="text" name="' . $name('address') . '" value="' . $value('address') . '" maxlength="255" required data-party-field="address">' . $err($party . '_address') . '</label>';
    $out .= '<label class="dolitmd-request__field' . $bad($party . '_zip') . '">' . $label('TmdPublicRequestZip', true);
    $out .= '<input type="text" name="' . $name('zip') . '" value="' . $value('zip') . '" maxlength="16" required data-party-field="zip">' . $err($party . '_zip') . '</label>';
    $out .= '<label class="dolitmd-request__field' . $bad($party . '_town') . '">' . $label('TmdPublicRequestTown', true);
    $out .= '<input type="text" name="' . $name('town') . '" value="' . $value('town') . '" maxlength="64" required data-party-field="town">' . $err($party . '_town') . '</label>';
    $out .= '<label class="dolitmd-request__field' . $bad($party . '_country') . '">' . $label('TmdPublicRequestCountry', true);
    $out .= '<select name="' . $name('country') . '" required data-party-field="country"' . ($party === 'consignee' ? ' data-destination' : '') . '>' . $country . '</select>' . $err($party . '_country') . '</label>';
    $out .= '<label class="dolitmd-request__field">' . $label('TmdPublicRequestPhone');
    $out .= '<input type="tel" name="' . $name('phone') . '" value="' . $value('phone') . '" maxlength="40" data-party-field="phone"></label>';
    $out .= '</div></div>';

    return $out;
};

// One product line; key '__key__' for the model the script copies
$goodsLine = static function ($key, array $item) use ($langs, $err, $bad, $label, $options, $accept): string {
    $item  = $item + TmdPublicRequest::emptyLine();
    $name  = static function (string $field) use ($key): string {
        return 'goods[' . $key . '][' . $field . ']';
    };
    $value = static function (string $field) use ($item): string {
        return dol_escape_htmltag((string) ($item[$field] ?? ''));
    };
    $e = static function (string $field) use ($key, $err): string {
        return $err('goods_' . $key . '_' . $field);
    };
    $b = static function (string $field) use ($key, $bad): string {
        return $bad('goods_' . $key . '_' . $field);
    };
    $type  = TmdPublicRequest::batteryType($item);
    $units = ' data-unit-ion="Wh" data-unit-metal="g"';

    $out  = '<div class="dolitmd-request__goods-line" data-goods-line data-key="' . $key . '">';
    $out .= '<div class="dolitmd-request__goods-head"><span class="dolitmd-request__goods-number">' . $langs->trans('TmdPublicRequestGoodsLine') . ' <span data-goods-number>1</span></span>';
    $out .= '<button type="button" class="dolitmd-request__remove" data-goods-remove title="' . dol_escape_htmltag($langs->trans('Delete')) . '"><i class="fas fa-trash-alt"></i></button></div>';

    $out .= '<div class="dolitmd-request__grid dolitmd-request__grid--goods">';
    $out .= '<label class="dolitmd-request__field' . $b('ref') . '">' . $label('TmdPublicRequestProduct', true);
    $out .= '<input type="text" name="' . $name('ref') . '" value="' . $value('ref') . '" maxlength="64" required autocapitalize="characters" data-line-ref>' . $e('ref') . '</label>';
    $out .= '<label class="dolitmd-request__field' . $b('un') . '">' . $label('TmdPublicRequestUn', true);
    $out .= '<span class="dolitmd-request__prefixed"><span class="dolitmd-request__prefix">UN</span><input type="text" name="' . $name('un') . '" value="' . $value('un') . '" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" list="dolitmd-un-list" required data-line-un></span><span class="dolitmd-request__help">' . $langs->trans('TmdPublicRequestUnHelp') . '</span>' . $e('un') . '</label>';
    $out .= '<label class="dolitmd-request__field' . $b('kind') . '" data-battery-only' . ($type === '' ? ' hidden' : '') . '>' . $label('TmdPublicRequestBatteryKind', true);
    $out .= '<select name="' . $name('kind') . '" required>' . $options(TmdPublicRequest::BATTERY_KINDS, 'TmdPublicBattery', $item['kind'], false) . '</select>' . $e('kind') . '</label>';
    $out .= '<label class="dolitmd-request__field' . $b('energy') . '" data-battery-only' . ($type === '' ? ' hidden' : '') . '>';
    $out .= '<span class="dolitmd-request__label"><span data-energy-label data-label-ion="' . dol_escape_htmltag($langs->trans('TmdPublicRequestEnergy')) . '" data-label-metal="' . dol_escape_htmltag($langs->trans('TmdPublicRequestLithium')) . '">' . $langs->trans($type === 'metal' ? 'TmdPublicRequestLithium' : 'TmdPublicRequestEnergy') . '</span> <em>*</em></span>';
    $out .= '<span class="dolitmd-request__prefixed dolitmd-request__prefixed--after"><input type="text" name="' . $name('energy') . '" value="' . $value('energy') . '" inputmode="decimal" required data-line-energy><span class="dolitmd-request__prefix" data-energy-unit' . $units . '>' . ($type === 'metal' ? 'g' : 'Wh') . '</span></span>' . $e('energy') . '</label>';
    $out .= '</div>';

    // Contained in an equipment or packed with it: UN 3481 and 3091 only
    $equipment = in_array($item['un'], TmdPublicRequest::EQUIPMENT_UN, true);
    $out .= '<div class="dolitmd-request__choice' . $b('packing') . '" data-equipment-only' . ($equipment ? '' : ' hidden') . '>';
    foreach (['in', 'with'] as $packing) {
        $out .= '<label class="dolitmd-request__check"><input type="radio" name="' . $name('packing') . '" value="' . $packing . '"' . ($item['packing'] === $packing ? ' checked' : '') . ' required> <span>' . $langs->trans('TmdPublicRequestPacking' . ucfirst($packing)) . '</span></label>';
    }
    $out .= $e('packing') . '</div>';

    $out .= '<div class="dolitmd-request__grid dolitmd-request__grid--goods">';
    $out .= '<label class="dolitmd-request__field' . $b('per_package') . '">' . $label('TmdPublicRequestPerPackage', true);
    $out .= '<input type="number" name="' . $name('per_package') . '" value="' . $value('per_package') . '" min="1" step="1" required data-line-per-package>' . $e('per_package') . '</label>';
    $out .= '<label class="dolitmd-request__field' . $b('packages') . '">' . $label('TmdPublicRequestPackages', true);
    $out .= '<input type="number" name="' . $name('packages') . '" value="' . $value('packages') . '" min="1" step="1" required data-line-packages>' . $e('packages') . '</label>';
    $out .= '<label class="dolitmd-request__field' . $b('net') . '">' . $label('TmdPublicRequestNet', true);
    $out .= '<span class="dolitmd-request__prefixed dolitmd-request__prefixed--after"><input type="text" name="' . $name('net') . '" value="' . $value('net') . '" inputmode="decimal" required data-line-net><span class="dolitmd-request__prefix">kg</span></span>' . $e('net') . '</label>';
    $out .= '<label class="dolitmd-request__field' . $b('gross') . '">' . $label('TmdPublicRequestGross');
    $out .= '<span class="dolitmd-request__prefixed dolitmd-request__prefixed--after"><input type="text" name="' . $name('gross') . '" value="' . $value('gross') . '" inputmode="decimal" data-line-gross placeholder="' . dol_escape_htmltag($langs->trans('TmdPublicRequestGrossPlaceholder')) . '"><span class="dolitmd-request__prefix">kg</span></span>' . $e('gross') . '</label>';
    $out .= '</div>';

    $out .= '<div class="dolitmd-request__grid dolitmd-request__grid--goods">';
    $out .= '<label class="dolitmd-request__field' . $b('packaging') . '">' . $label('TmdPublicRequestPackaging');
    $out .= '<select name="' . $name('packaging') . '">' . $options(TmdPublicRequest::PACKAGINGS, 'TmdPublicPackaging', $item['packaging']) . '</select>' . $e('packaging') . '</label>';
    $out .= '</div>';

    $out .= '<div class="dolitmd-request__specials"><span class="dolitmd-request__help">' . $langs->trans('TmdPublicRequestSpecialAsk') . '</span>';
    foreach (TmdPublicRequest::SPECIALS as $special) {
        $out .= '<label class="dolitmd-request__check"><input type="checkbox" name="' . $name('special') . '[]" value="' . $special . '"' . (in_array($special, $item['special'], true) ? ' checked' : '') . '> <span>' . $langs->trans('TmdPublicSpecial' . $special) . '</span></label>';
    }
    $out .= '</div>';
    $out .= '<p class="dolitmd-request__sp188" data-sp188 hidden></p>';
    $out .= '<ul class="dolitmd-request__line-warns" data-line-warns hidden></ul></div>';

    return $out;
};

$kindLabels = ['shipment' => 'fa-truck-loading', 'pickup' => 'fa-dolly'];
?>
<div class="dolitmd-public dolitmd-request">
    <div class="dolitmd-public__brand">
        <?php if ($logoFile !== '') : ?>
            <img class="dolitmd-public__logo" src="<?php echo dol_escape_htmltag(DOL_URL_ROOT . '/viewimage.php?modulepart=mycompany&entity=' . $entityId . '&file=' . urlencode($logoFile)); ?>" alt="<?php echo dol_escape_htmltag($companyName); ?>">
        <?php else : ?>
            <span class="dolitmd-public__company"><?php echo dol_escape_htmltag($companyName); ?></span>
        <?php endif; ?>
    </div>

    <div class="public-card__container dolitmd-public__card">
        <div class="dolitmd-public__intro">
            <span class="dolitmd-public__icon"><i class="fas fa-file-signature"></i></span>
            <h1 class="dolitmd-public__title"><?php echo $langs->trans('TmdPublicRequestTitle'); ?></h1>
            <p class="dolitmd-public__lead"><?php echo $langs->trans($available ? 'TmdPublicRequestLead' : 'TmdPublicRequestUnavailable'); ?></p>
        </div>

    <?php if (!$available) : ?>
        <?php if ($contact !== '') : ?>
            <p class="dolitmd-request__center"><a class="dolitmd-public__button" href="<?php echo dol_escape_htmltag('mailto:' . $contact); ?>"><i class="far fa-envelope"></i><?php echo dol_escape_htmltag($contact); ?></a></p>
        <?php endif; ?>
    <?php else : ?>
        <?php if (!empty($errors)) : ?>
            <div class="dolitmd-public__notice dolitmd-public__notice--error dolitmd-request__notice" role="alert">
                <i class="fas fa-exclamation-circle"></i>
                <span><?php echo dol_escape_htmltag($errors[''] ?? $langs->transnoentities('TmdPublicRequestFixErrors')); ?> <?php echo $langs->trans('TmdPublicRequestFilesAgain'); ?></span>
            </div>
        <?php endif; ?>

        <?php // The entity in the address: kept when PHP drops the fields of a sending too big ?>
        <form class="dolitmd-request__form" method="POST" action="<?php echo dol_escape_htmltag($_SERVER['PHP_SELF'] . '?entity=' . $entityId); ?>" enctype="multipart/form-data" data-dolitmd-request
              data-max-file="<?php echo (int) $limits['file']; ?>"
              data-max-total="<?php echo (int) $limits['total']; ?>"
              data-text-file-big="<?php echo dol_escape_htmltag($langs->transnoentitiesnoconv('TmdPublicRequestFileTooBig', '%s', '%s')); ?>"
              data-text-files-big="<?php echo dol_escape_htmltag($langs->transnoentitiesnoconv('TmdPublicRequestFilesTooBig', '%s', '%s')); ?>"
              data-europe="<?php echo dol_escape_htmltag(json_encode($request->europeIds())); ?>"
              data-reference-url="<?php echo dol_escape_htmltag(dol_buildpath('/dolitmd/public/tmd/reference.php', 1) . '?entity=' . $entityId); ?>"
              data-max-article="<?php echo TmdPublicRequest::MAX_KG_PER_ARTICLE; ?>"
              data-sp188="<?php echo dol_escape_htmltag(json_encode(['limits' => TmdPublicRequest::SP188_LIMITS, 'package_un' => TmdPublicRequest::SP188_PACKAGE_UN, 'package_kg' => TmdPublicRequest::SP188_MAX_PACKAGE_KG, 'yes' => $langs->trans('TmdPublicRequestSp188Yes'), 'energy' => $langs->trans('TmdPublicRequestSp188NoEnergy', '%s'), 'special' => $langs->trans('TmdPublicRequestSp188NoSpecial'), 'weight' => $langs->trans('TmdPublicRequestSp188NoWeight', TmdPublicRequest::SP188_MAX_PACKAGE_KG)])); ?>"
              data-text-energy="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestUsualEnergy', '%s')); ?>"
              data-text-heavy="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestHeavy', '%s')); ?>"
              data-text-gross-less="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestBadGross')); ?>"
              data-text-gross-equal="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestGrossEqual')); ?>">
            <input type="hidden" name="action" value="send">
            <input type="hidden" name="entity" value="<?php echo $entityId; ?>">
            <input type="hidden" name="started" value="<?php echo dol_escape_htmltag(TmdPublicRequest::startStamp()); ?>">
            <?php // Left empty by a person: hidden from view and from the screen readers ?>
            <div class="dolitmd-request__trap" aria-hidden="true">
                <label>Website <input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label>
            </div>
            <datalist id="dolitmd-un-list">
                <?php foreach (array_keys(TmdPublicRequest::BATTERY_UN) as $un) : ?>
                    <option value="<?php echo $un; ?>"><?php echo $langs->trans('TmdPublicRequestUn' . $un); ?></option>
                <?php endforeach; ?>
            </datalist>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">1</span><?php echo $langs->trans('TmdPublicRequestYou'); ?></legend>
                <div class="dolitmd-request__grid">
                    <label class="dolitmd-request__field<?php echo $bad('name'); ?>"><?php echo $label('TmdPublicRequestName', true); ?>
                        <input type="text" name="name" value="<?php echo $val('name'); ?>" maxlength="128" autocomplete="name" required data-remember><?php echo $err('name'); ?></label>
                    <label class="dolitmd-request__field"><?php echo $label('TmdPublicRequestCompany'); ?>
                        <input type="text" name="company" value="<?php echo $val('company'); ?>" maxlength="128" autocomplete="organization" data-remember></label>
                    <label class="dolitmd-request__field<?php echo $bad('email'); ?>"><?php echo $label('TmdPublicRequestEmail', true); ?>
                        <input type="email" name="email" value="<?php echo $val('email'); ?>" maxlength="255" autocomplete="email" required data-remember><?php echo $err('email'); ?>
                        <span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestEmailHelp'); ?></span></label>
                    <label class="dolitmd-request__field"><?php echo $label('TmdPublicRequestPhone'); ?>
                        <input type="tel" name="phone" value="<?php echo $val('phone'); ?>" maxlength="40" autocomplete="tel" data-remember></label>
                </div>
            </fieldset>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">2</span><?php echo $langs->trans('TmdPublicRequestRequest'); ?></legend>
                <?php echo $label('TmdPublicRequestKind', true); ?>
                <div class="dolitmd-request__cards" role="radiogroup">
                    <?php foreach ($kindLabels as $kind => $icon) : ?>
                        <label class="dolitmd-request__card">
                            <input type="radio" name="kind" value="<?php echo $kind; ?>"<?php echo $values['kind'] === $kind ? ' checked' : ''; ?> required data-kind>
                            <span class="dolitmd-request__card-body">
                                <i class="fas <?php echo $icon; ?>"></i>
                                <span class="dolitmd-request__card-name"><?php echo $langs->trans('TmdPublicRequestKind' . ucfirst($kind)); ?></span>
                                <span class="dolitmd-request__card-help"><?php echo $langs->trans('TmdPublicRequestKind' . ucfirst($kind) . 'Help'); ?></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <?php echo $err('kind'); ?>

                <div class="dolitmd-request__grid">
                    <label class="dolitmd-request__field"><?php echo $label('TmdPublicRequestSite'); ?>
                        <input type="text" name="site" value="<?php echo $val('site'); ?>" maxlength="16" autocapitalize="characters" data-remember>
                        <span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestSiteHelp'); ?></span></label>
                    <label class="dolitmd-request__field<?php echo $bad('doc_ref'); ?>"><?php echo $label('TmdPublicRequestDocRef', true); ?>
                        <input type="text" name="doc_ref" value="<?php echo $val('doc_ref'); ?>" maxlength="32" placeholder="X1234567" autocapitalize="characters" required><?php echo $err('doc_ref'); ?></label>
                    <label class="dolitmd-request__field"><?php echo $label('TmdPublicRequestEndCustomer'); ?>
                        <input type="text" name="end_customer" value="<?php echo $val('end_customer'); ?>" maxlength="128">
                        <span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestEndCustomerHelp'); ?></span></label>
                </div>
            </fieldset>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">3</span><?php echo $langs->trans('TmdPublicRequestAddresses'); ?></legend>
                <?php echo $partyBlock('shipper'); ?>
                <?php echo $partyBlock('consignee'); ?>
                <div class="dolitmd-request__alert" data-outside-europe hidden>
                    <p><i class="fas fa-globe-americas"></i><?php echo $langs->trans('TmdPublicRequestOutsideEurope'); ?></p>
                    <div class="dolitmd-request__choice">
                        <?php foreach (['air' => 'fa-plane', 'sea' => 'fa-ship'] as $transport => $icon) : ?>
                            <label class="dolitmd-request__check"><input type="radio" name="transport" value="<?php echo $transport; ?>"<?php echo $values['transport'] === $transport ? ' checked' : ''; ?>> <span><i class="fas <?php echo $icon; ?>"></i> <?php echo $langs->trans('TmdPublicRequestTransport' . ucfirst($transport)); ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </fieldset>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">4</span><?php echo $langs->trans('TmdPublicRequestGoods'); ?></legend>
                <p class="dolitmd-request__help dolitmd-request__intro-help"><?php echo $langs->trans('TmdPublicRequestGoodsHelp'); ?></p>
                <div class="dolitmd-request__goods" data-goods-list data-goods-max="<?php echo TmdPublicRequest::MAX_GOODS; ?>">
                    <?php foreach ($values['goods'] as $key => $item) {
                        echo $goodsLine($key, $item);
                    } ?>
                </div>
                <template data-goods-template><?php echo $goodsLine('__key__', []); ?></template>
                <button type="button" class="dolitmd-public__button dolitmd-public__button--light" data-goods-add><i class="fas fa-plus"></i><?php echo $langs->trans('TmdPublicRequestGoodsAdd'); ?></button>
                <label class="dolitmd-request__field dolitmd-request__field--full dolitmd-request__sds<?php echo $bad('sds'); ?>"><?php echo $label('TmdPublicRequestSds', true); ?>
                    <input type="file" name="sds[]" multiple required accept="<?php echo $accept; ?>" data-sds>
                    <span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestSdsHelp'); ?></span>
                    <?php echo $err('sds'); ?></label>
            </fieldset>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">5</span><?php echo $langs->trans('TmdPublicRequestPalletsTitle'); ?></legend>
                <label class="dolitmd-request__check">
                    <input type="checkbox" name="palletized" value="1"<?php echo $values['palletized'] ? ' checked' : ''; ?> data-palletized>
                    <span><strong><?php echo $langs->trans('TmdPublicRequestPalletized'); ?></strong></span>
                </label>
                <div class="dolitmd-request__pallets" data-pallets-block<?php echo $values['palletized'] ? '' : ' hidden'; ?>
                     data-split="<?php echo dol_escape_htmltag(json_encode((object) $values['split'])); ?>"
                     data-weights="<?php echo dol_escape_htmltag(json_encode((object) $values['weights'])); ?>">
                    <div class="dolitmd-request__grid">
                        <label class="dolitmd-request__field<?php echo $bad('pallets'); ?>"><?php echo $label('TmdPublicRequestPalletsCount', true); ?>
                            <input type="number" name="pallets" value="<?php echo $val('pallets'); ?>" min="1" max="<?php echo TmdPublicRequest::MAX_PALLETS; ?>" step="1" required data-pallets-count><?php echo $err('pallets'); ?></label>
                        <label class="dolitmd-request__check dolitmd-request__check--field">
                            <input type="checkbox" name="overpack" value="1"<?php echo $values['overpack'] ? ' checked' : ''; ?>>
                            <span><strong><?php echo $langs->trans('TmdPublicRequestOverpack'); ?></strong><br><span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestOverpackHelp'); ?></span></span>
                        </label>
                    </div>
                    <p class="dolitmd-request__help" data-split-help hidden><?php echo $langs->trans('TmdPublicRequestSplitHelp'); ?></p>
                    <div class="dolitmd-request__split" data-split-table
                         data-label-pallet="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestPallet', '%s')); ?>"
                         data-label-weight="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestPalletWeight')); ?>"
                         data-label-product="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestProduct')); ?>"></div>
                    <p class="dolitmd-request__warn" data-split-warn hidden data-text="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestSplitWarn')); ?>"></p>
                </div>
            </fieldset>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">6</span><?php echo $langs->trans('TmdPublicRequestPhotosTitle'); ?></legend>
                <label class="dolitmd-request__field dolitmd-request__field--full<?php echo $bad('photos'); ?>"><?php echo $label('TmdPublicRequestPhotos'); ?>
                    <input type="file" name="photos[]" multiple accept="<?php echo $accept; ?>">
                    <span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestPhotosHelp'); ?></span><?php echo $err('photos'); ?></label>
                <label class="dolitmd-request__field dolitmd-request__field--full dolitmd-request__comment"><?php echo $label('TmdPublicRequestComment'); ?>
                    <textarea name="comment" rows="3" maxlength="5000" placeholder="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestCommentPlaceholder')); ?>"><?php echo $val('comment'); ?></textarea></label>
            </fieldset>

            <div class="dolitmd-request__submit">
                <p class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestSubmitHelp'); ?></p>
                <button type="submit" class="dolitmd-public__button" data-request-submit><i class="fas fa-paper-plane"></i><?php echo $langs->trans('TmdPublicRequestSend'); ?></button>
            </div>
        </form>
    <?php endif; ?>
    </div>

    <p class="dolitmd-public__footer">
        <a href="<?php echo dol_escape_htmltag(dol_buildpath('/dolitmd/public/tmd/tracking.php', 1) . '?entity=' . $entityId); ?>"><?php echo $langs->trans('TmdPublicRequestFollowLink'); ?></a>
        <?php if ($companyName !== '') : ?> · <?php echo dol_escape_htmltag($companyName); ?><?php endif; ?>
    </p>
</div>
