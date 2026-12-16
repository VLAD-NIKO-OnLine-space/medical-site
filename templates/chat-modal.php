<?php
// окно чата «Обмен опытом» — только для клиента с доступом; глава подставляется скриптом chat.js
$page['scripts'][] = '/assets/js/chat.js';
?>
<dialog class="review-modal chat-modal ym-hide-content" data-chat-modal aria-labelledby="chat-title" tabindex="-1">
<button class="review-modal__close" type="button" data-chat-close aria-label="Закрыть"><?= icon('x', '', 22) ?></button>
<div class="exchange-modal__head">
<span class="exchange-modal__icon"><?= icon('message-circle', '', 28) ?></span>
<div>
<p class="exchange-modal__title" id="chat-title"><?= e(content('program')['exchange_label']) ?></p>
<p class="exchange-modal__chapter" data-chat-chapter></p>
</div>
</div>
<div class="chat-modal__list" data-chat-list aria-live="polite"></div>
<?php if (current_doctor()): ?>
<?php /* врач только читает — формы нет (сервер тоже не примет сообщение) */ ?>
<p class="chat-modal__readonly"><?= icon('eye', '', 18) ?><?= e(typo('У доступа врача обсуждения только для чтения: так советы пациенток не смешиваются с мнением специалиста.')) ?></p>
<?php else: ?>
<form class="chat-modal__form ym-disable-submit" data-chat-form>
<label class="visually-hidden" for="chat-text">Комментарий</label>
<textarea class="chat-modal__input ym-disable-keys" id="chat-text" name="text" rows="4" maxlength="<?= CHAT_MAX ?>" placeholder="Поделитесь опытом или задайте вопрос" required></textarea>
<button class="btn chat-modal__send" type="submit" disabled><?= icon('send', '', 18) ?>Отправить</button>
</form>
<?php endif; ?>
<p class="chat-modal__error" data-chat-error role="alert" hidden></p>
<div class="chat-modal__auth" data-chat-auth hidden>
<p data-chat-auth-text></p>
<a class="btn" href="/vhod/" data-chat-auth-link><?= icon('door-closed', 'door-open') ?>Войти снова</a>
</div>
<p class="chat-modal__note"><small>Сообщения видят все зрители с доступом. Не публикуйте личные данные. Советы участников — не замена консультации врача.</small></p>
</dialog>
