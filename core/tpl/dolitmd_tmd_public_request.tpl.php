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
 * \brief   Public form of a DGD request: the requester, the shipment, the consignee, the goods (one line each, added
 *          by js/modules/publicrequest.js), the files. Unavailable: a word and the address to write to
 *
 * Rendered by public/tmd/request.php (inherits its scope).
 * Expects: $available, $values, $errors, $countries, $contact, $conf, $langs, $mysoc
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

// One line of goods; index '__index__' for the model the script copies
$goodsLine = static function ($index, array $item) use ($langs, $err, $bad): string {
    $name = static function (string $key) use ($index): string {
        return 'goods[' . $index . '][' . $key . ']';
    };
    $value = static function (string $key) use ($item): string {
        return dol_escape_htmltag((string) ($item[$key] ?? ''));
    };
    $packagings = '<option value="">' . $langs->trans('TmdPublicRequestChoose') . '</option>';
    foreach (TmdPublicRequest::PACKAGINGS as $code) {
        $packagings .= '<option value="' . $code . '"' . (($item['packaging'] ?? '') === $code ? ' selected' : '') . '>' . $langs->trans('TmdPublicPackaging' . $code) . '</option>';
    }
    $out  = '<div class="dolitmd-request__goods-line" data-goods-line>';
    $out .= '<div class="dolitmd-request__goods-head"><span class="dolitmd-request__goods-number">' . $langs->trans('TmdPublicRequestGoodsLine') . ' <span data-goods-number>' . (is_int($index) ? $index + 1 : 1) . '</span></span>';
    $out .= '<button type="button" class="dolitmd-request__remove" data-goods-remove title="' . dol_escape_htmltag($langs->trans('Delete')) . '"><i class="fas fa-trash-alt"></i></button></div>';
    $out .= '<div class="dolitmd-request__grid dolitmd-request__grid--goods">';
    $out .= '<label class="dolitmd-request__field' . $bad('goods_' . $index . '_un') . '"><span class="dolitmd-request__label">' . $langs->trans('TmdPublicRequestUn') . ' <em>*</em></span>';
    $out .= '<span class="dolitmd-request__prefixed"><span class="dolitmd-request__prefix">UN</span><input type="text" name="' . $name('un') . '" value="' . $value('un') . '" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="3480" required></span>' . $err('goods_' . $index . '_un') . '</label>';
    $out .= '<label class="dolitmd-request__field dolitmd-request__field--wide"><span class="dolitmd-request__label">' . $langs->trans('TmdPublicRequestProduct') . '</span>';
    $out .= '<input type="text" name="' . $name('product') . '" value="' . $value('product') . '" maxlength="128" placeholder="' . dol_escape_htmltag($langs->trans('TmdPublicRequestProductPlaceholder')) . '"></label>';
    $out .= '<label class="dolitmd-request__field' . $bad('goods_' . $index . '_packages') . '"><span class="dolitmd-request__label">' . $langs->trans('TmdPublicRequestPackages') . ' <em>*</em></span>';
    $out .= '<input type="number" name="' . $name('packages') . '" value="' . $value('packages') . '" min="1" step="1" required>' . $err('goods_' . $index . '_packages') . '</label>';
    $out .= '<label class="dolitmd-request__field"><span class="dolitmd-request__label">' . $langs->trans('TmdPublicRequestPackaging') . '</span><select name="' . $name('packaging') . '">' . $packagings . '</select></label>';
    $out .= '<label class="dolitmd-request__field' . $bad('goods_' . $index . '_weight') . '"><span class="dolitmd-request__label">' . $langs->trans('TmdPublicRequestWeight') . ' <em>*</em></span>';
    $out .= '<span class="dolitmd-request__prefixed dolitmd-request__prefixed--after"><input type="text" name="' . $name('weight') . '" value="' . $value('weight') . '" inputmode="decimal" required><span class="dolitmd-request__prefix">kg</span></span>' . $err('goods_' . $index . '_weight') . '</label>';
    $out .= '<label class="dolitmd-request__field' . $bad('goods_' . $index . '_energy') . '"><span class="dolitmd-request__label">' . $langs->trans('TmdPublicRequestEnergy') . '</span>';
    $out .= '<span class="dolitmd-request__prefixed dolitmd-request__prefixed--after"><input type="text" name="' . $name('energy') . '" value="' . $value('energy') . '" inputmode="decimal"><span class="dolitmd-request__prefix">Wh</span></span>' . $err('goods_' . $index . '_energy') . '</label>';
    $out .= '</div></div>';

    return $out;
};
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

        <form class="dolitmd-request__form" method="POST" action="<?php echo dol_escape_htmltag($_SERVER['PHP_SELF']); ?>" enctype="multipart/form-data" data-dolitmd-request>
            <input type="hidden" name="token" value="<?php echo newToken(); ?>">
            <input type="hidden" name="action" value="send">
            <input type="hidden" name="entity" value="<?php echo $entityId; ?>">
            <input type="hidden" name="started" value="<?php echo dol_escape_htmltag(TmdPublicRequest::startStamp()); ?>">
            <?php // Left empty by a person: hidden from view and from the screen readers ?>
            <div class="dolitmd-request__trap" aria-hidden="true">
                <label>Website <input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label>
            </div>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">1</span><?php echo $langs->trans('TmdPublicRequestYou'); ?></legend>
                <div class="dolitmd-request__grid">
                    <label class="dolitmd-request__field<?php echo $bad('name'); ?>"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestName'); ?> <em>*</em></span>
                        <input type="text" name="name" value="<?php echo $val('name'); ?>" maxlength="128" autocomplete="name" required data-remember><?php echo $err('name'); ?></label>
                    <label class="dolitmd-request__field<?php echo $bad('company'); ?>"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestCompany'); ?></span>
                        <input type="text" name="company" value="<?php echo $val('company'); ?>" maxlength="128" autocomplete="organization" placeholder="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestCompanyPlaceholder')); ?>" data-remember></label>
                    <label class="dolitmd-request__field<?php echo $bad('email'); ?>"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestEmail'); ?> <em>*</em></span>
                        <input type="email" name="email" value="<?php echo $val('email'); ?>" maxlength="255" autocomplete="email" required data-remember><?php echo $err('email'); ?>
                        <span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestEmailHelp'); ?></span></label>
                    <label class="dolitmd-request__field"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestPhone'); ?></span>
                        <input type="tel" name="phone" value="<?php echo $val('phone'); ?>" maxlength="40" autocomplete="tel" data-remember></label>
                </div>
            </fieldset>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">2</span><?php echo $langs->trans('TmdPublicRequestShipment'); ?></legend>
                <span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestTransport'); ?> <em>*</em></span>
                <div class="dolitmd-request__transports" role="radiogroup">
                    <?php foreach (['road' => 'fa-truck', 'air' => 'fa-plane', 'sea' => 'fa-ship'] as $transport => $icon) : ?>
                        <label class="dolitmd-request__transport">
                            <input type="radio" name="transport" value="<?php echo $transport; ?>"<?php echo $values['transport'] === $transport ? ' checked' : ''; ?> required data-transport>
                            <span class="dolitmd-request__transport-card">
                                <i class="fas <?php echo $icon; ?>"></i>
                                <span class="dolitmd-request__transport-name"><?php echo $langs->trans('TmdPublicRequestTransport' . ucfirst($transport)); ?></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <?php echo $err('transport'); ?>
                <p class="dolitmd-request__info" data-transport-info<?php echo $values['transport'] === 'road' ? ' hidden' : ''; ?>><i class="fas fa-info-circle"></i><?php echo $langs->trans('TmdPublicRequestSubcontractedInfo'); ?></p>

                <div class="dolitmd-request__grid">
                    <label class="dolitmd-request__field<?php echo $bad('doc_ref'); ?>"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdDocRef'); ?> <em>*</em></span>
                        <input type="text" name="doc_ref" value="<?php echo $val('doc_ref'); ?>" maxlength="32" placeholder="X1719063" autocapitalize="characters" required><?php echo $err('doc_ref'); ?></label>
                    <label class="dolitmd-request__field"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdOrderRef'); ?></span>
                        <input type="text" name="order_ref" value="<?php echo $val('order_ref'); ?>" maxlength="64">
                        <span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestOrderRefHelp'); ?></span></label>
                    <label class="dolitmd-request__field"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestEndCustomer'); ?></span>
                        <input type="text" name="end_customer" value="<?php echo $val('end_customer'); ?>" maxlength="128" placeholder="ELECTRA"></label>
                    <label class="dolitmd-request__field<?php echo $bad('pickup_date'); ?>"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestPickupDate'); ?></span>
                        <input type="date" name="pickup_date" value="<?php echo $val('pickup_date'); ?>" min="<?php echo dol_print_date(dol_now(), '%Y-%m-%d'); ?>"><?php echo $err('pickup_date'); ?></label>
                </div>
                <label class="dolitmd-request__check">
                    <input type="checkbox" name="overpack" value="1"<?php echo $values['overpack'] ? ' checked' : ''; ?>>
                    <span><strong><?php echo $langs->trans('TmdPublicRequestOverpack'); ?></strong> <span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestOverpackHelp'); ?></span></span>
                </label>
            </fieldset>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">3</span><?php echo $langs->trans('TmdPublicRequestConsignee'); ?></legend>
                <div class="dolitmd-request__grid">
                    <label class="dolitmd-request__field<?php echo $bad('consignee_name'); ?>"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestConsigneeName'); ?> <em>*</em></span>
                        <input type="text" name="consignee_name" value="<?php echo $val('consignee_name'); ?>" maxlength="128" placeholder="MADRID FUENLABRADA" required><?php echo $err('consignee_name'); ?></label>
                    <label class="dolitmd-request__field<?php echo $bad('consignee_country'); ?>"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestCountry'); ?> <em>*</em></span>
                        <select name="consignee_country" required>
                            <option value=""><?php echo $langs->trans('TmdPublicRequestChoose'); ?></option>
                            <?php foreach ($countries as $countryId => $countryLabel) : ?>
                                <option value="<?php echo (int) $countryId; ?>"<?php echo (int) $values['consignee_country'] === (int) $countryId ? ' selected' : ''; ?>><?php echo dol_escape_htmltag($countryLabel); ?></option>
                            <?php endforeach; ?>
                        </select><?php echo $err('consignee_country'); ?></label>
                    <label class="dolitmd-request__field dolitmd-request__field--full<?php echo $bad('consignee_address'); ?>"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestConsigneeAddress'); ?> <em>*</em></span>
                        <textarea name="consignee_address" rows="3" maxlength="1000" required placeholder="<?php echo dol_escape_htmltag($langs->trans('TmdPublicRequestConsigneeAddressPlaceholder')); ?>"><?php echo $val('consignee_address'); ?></textarea><?php echo $err('consignee_address'); ?></label>
                </div>
            </fieldset>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">4</span><?php echo $langs->trans('TmdPublicRequestGoods'); ?></legend>
                <p class="dolitmd-request__help dolitmd-request__intro-help"><?php echo $langs->trans('TmdPublicRequestGoodsHelp'); ?></p>
                <div class="dolitmd-request__goods" data-goods-list data-goods-max="<?php echo TmdPublicRequest::MAX_GOODS; ?>">
                    <?php foreach ($values['goods'] as $index => $item) {
                        echo $goodsLine($index, $item);
                    } ?>
                </div>
                <template data-goods-template><?php echo $goodsLine('__index__', []); ?></template>
                <button type="button" class="dolitmd-public__button dolitmd-public__button--light" data-goods-add><i class="fas fa-plus"></i><?php echo $langs->trans('TmdPublicRequestGoodsAdd'); ?></button>
            </fieldset>

            <fieldset class="dolitmd-request__section">
                <legend class="dolitmd-request__legend"><span class="dolitmd-request__step">5</span><?php echo $langs->trans('TmdPublicRequestFiles'); ?></legend>
                <div class="dolitmd-request__grid">
                    <label class="dolitmd-request__field dolitmd-request__drop<?php echo $bad('sds'); ?>"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestSds'); ?> <em>*</em></span>
                        <input type="file" name="sds[]" multiple required accept="<?php echo '.' . implode(',.', TmdPublicRequest::FILE_EXTENSIONS); ?>" data-file-input>
                        <span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestSdsHelp'); ?></span><?php echo $err('sds'); ?></label>
                    <label class="dolitmd-request__field dolitmd-request__drop<?php echo $bad('others'); ?>"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestOthers'); ?></span>
                        <input type="file" name="others[]" multiple accept="<?php echo '.' . implode(',.', TmdPublicRequest::FILE_EXTENSIONS); ?>" data-file-input>
                        <span class="dolitmd-request__help"><?php echo $langs->trans('TmdPublicRequestOthersHelp'); ?></span><?php echo $err('others'); ?></label>
                </div>
                <label class="dolitmd-request__field dolitmd-request__field--full"><span class="dolitmd-request__label"><?php echo $langs->trans('TmdPublicRequestComment'); ?></span>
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
