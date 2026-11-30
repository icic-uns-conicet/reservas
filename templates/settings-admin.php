<div id="reservas-admin-settings" class="section">
    <h2><?php p($l->t('Acceso a Reservas')); ?></h2>
    <p><?php p($l->t('Configure los grupos que pueden usar la aplicación. Los usuarios fuera de ambos grupos no podrán acceder.')); ?></p>

    <label for="reservas-recurring-groups" style="display: flex; flex-direction: column; align-items: flex-start;">
        <?php p($l->t('Grupo(s) autorizado para reservas recurrentes')); ?>
        <select id="reservas-recurring-groups" multiple size="16" style="min-height: 20rem; width: 50%;">
            <?php foreach ($_['groups'] as $group): ?>
                <option value="<?php p($group['gid']); ?>" <?php print(in_array($group['gid'], $_['recurringGroups'], true) ? 'selected' : ''); ?>>
                    <?php p($group['displayName']); ?> (<?php p($group['gid']); ?>)
                </option>
            <?php endforeach; ?>
        </select>
        <p><?php p($l->t('Puedes seleccionar varios grupos manteniendo presionada la tecla Ctrl o Cmd.')); ?></p>
    </label>

    <label for="reservas-application-groups" style="display: flex; flex-direction: column; align-items: flex-start;">
        <?php p($l->t('Grupo(s) autorizado para utilizar la aplicación')); ?>
        <select id="reservas-application-groups" multiple size="16" style="min-height: 20rem; width: 50%;">
            <?php foreach ($_['groups'] as $group): ?>
                <option value="<?php p($group['gid']); ?>" <?php print(in_array($group['gid'], $_['applicationGroups'], true) ? 'selected' : ''); ?>>
                    <?php p($group['displayName']); ?> (<?php p($group['gid']); ?>)
                </option>
            <?php endforeach; ?>
        </select>
        <p><?php p($l->t('Puedes seleccionar varios grupos manteniendo presionada la tecla Ctrl o Cmd.')); ?></p>
    </label>

    <button id="reservas-save-settings" class="primary">
        <?php p($l->t('Guardar')); ?>
    </button>
    <span id="reservas-settings-status" role="status"></span>
</div>

<div id="reservas-calendar-feeds" class="section">
    <?php
    $holidayFeedUrl = 'https://calendar.google.com/calendar/ical/es.ar%23holiday%40group.v.calendar.google.com/public/basic.ics';
    $holidayFeedImported = in_array($holidayFeedUrl, array_column($_['calendarFeeds'], 'url'), true);
    ?>
    <h2><?php p($l->t('Calendarios externos')); ?></h2>
    <p><?php p($l->t('Importe calendarios públicos en formato ICS. Sus eventos se mostrarán en Reservas y bloquearán todos los espacios. La actualización es manual.')); ?></p>

    <form id="reservas-calendar-feed-form" style="display: flex; flex-direction: column; align-items: flex-start; gap: 8px; width: 100%; max-width: 42rem;">
        <label for="reservas-calendar-feed-name" style="display: flex; flex-direction: column; align-items: flex-start; gap: 4px; width: 100%;">
            <?php p($l->t('Nombre (opcional)')); ?>
            <input id="reservas-calendar-feed-name" type="text" maxlength="120" style="width: 100%; max-width: 42rem;">
        </label>

        <label for="reservas-calendar-feed-url" style="display: flex; flex-direction: column; align-items: flex-start; gap: 4px; width: 100%;">
            <?php p($l->t('URL pública HTTPS del calendario ICS')); ?>
            <input
                id="reservas-calendar-feed-url"
                type="url"
                required
                value="<?php p($holidayFeedImported ? '' : $holidayFeedUrl); ?>"
                style="width: 100%; max-width: 42rem;"
            >
        </label>
        <button id="reservas-calendar-feed-add" class="primary" type="submit">
            <?php p($l->t('Importar calendario')); ?>
        </button>
    </form>

    <p id="reservas-calendar-feed-status" role="status"></p>
    <ul
        id="reservas-calendar-feed-list"
        data-feeds="<?php p(json_encode($_['calendarFeeds'], JSON_THROW_ON_ERROR)); ?>"
    ></ul>
</div>

<?php script('reservas', 'settings-admin'); ?>
