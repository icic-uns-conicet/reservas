(function () {
    const settingsUrl = '/apps/reservas/api/settings'
    const saveButton = document.getElementById('reservas-save-settings')
    saveButton?.addEventListener('click', async function () {
        const status = document.getElementById('reservas-settings-status')
        status.textContent = ''

        try {
            await requestJSON(settingsUrl, {
                recurringGroups: Array.from(
                    document.getElementById('reservas-recurring-groups').selectedOptions,
                    (option) => option.value,
                ),
                applicationGroups: Array.from(
                    document.getElementById('reservas-application-groups').selectedOptions,
                    (option) => option.value,
                ),
            })
            status.textContent = 'Configuración guardada.'
        } catch (error) {
            status.textContent = error.message || 'No se pudo guardar la configuración.'
        }
    })

    const feedForm = document.getElementById('reservas-calendar-feed-form')
    const feedName = document.getElementById('reservas-calendar-feed-name')
    const feedUrl = document.getElementById('reservas-calendar-feed-url')
    const feedAddButton = document.getElementById('reservas-calendar-feed-add')
    const feedStatus = document.getElementById('reservas-calendar-feed-status')
    const feedList = document.getElementById('reservas-calendar-feed-list')
    let feeds = feedList ? JSON.parse(feedList.dataset.feeds || '[]') : []

    feedForm?.addEventListener('submit', async (event) => {
        event.preventDefault()
        feedStatus.textContent = ''
        feedAddButton.disabled = true
        try {
            const { feed } = await requestJSON(settingsUrl, {
                calendarFeedAction: 'add',
                name: feedName.value,
                url: feedUrl.value,
            })
            feedName.value = ''
            feedUrl.value = ''
            replaceFeeds([...feeds, feed])
            feedStatus.textContent = 'Calendario importado. Usa «Actualizar calendarios» en Reservas para ver los eventos.'
        } catch (error) {
            feedStatus.textContent = error.message || 'No se pudo importar el calendario.'
        } finally {
            feedAddButton.disabled = false
        }
    })

    async function requestJSON(url, body) {
        const response = await fetch(OC.generateUrl(url), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'requesttoken': OC.requestToken,
            },
            body: JSON.stringify(body),
        })
        const data = await response.json()
        if (!response.ok) {
            throw new Error(data.error || 'La solicitud no se pudo completar.')
        }
        return data
    }

    function renderFeeds(feeds) {
        feedList.replaceChildren()
        for (const feed of feeds) {
            const item = document.createElement('li')
            item.style.padding = '12px 0'
            item.style.borderBottom = '1px solid var(--color-border)'

            const title = document.createElement('strong')
            title.textContent = feed.name
            item.appendChild(title)

            const url = document.createElement('div')
            url.textContent = feed.url
            url.style.overflowWrap = 'anywhere'
            item.appendChild(url)

            const details = document.createElement('div')
            const syncedAt = feed.lastSynced
                ? new Date(feed.lastSynced).toLocaleString()
                : 'Sin sincronizar'
            details.textContent = `${feed.eventCount} eventos · Última actualización: ${syncedAt}`
            item.appendChild(details)

            const actions = document.createElement('div')
            actions.style.display = 'flex'
            actions.style.gap = '8px'
            actions.style.marginTop = '8px'

            const syncButton = document.createElement('button')
            syncButton.type = 'button'
            syncButton.className = 'secondary'
            syncButton.textContent = 'Sincronizar ahora'
            syncButton.addEventListener('click', () => syncFeed(feed.id, syncButton))
            actions.appendChild(syncButton)

            const deleteButton = document.createElement('button')
            deleteButton.type = 'button'
            deleteButton.className = 'secondary'
            deleteButton.textContent = 'Quitar'
            deleteButton.addEventListener('click', () => removeFeed(feed.id))
            actions.appendChild(deleteButton)

            item.appendChild(actions)
            feedList.appendChild(item)
        }
    }

    function replaceFeeds(updatedFeeds) {
        feeds = updatedFeeds
        feedList.dataset.feeds = JSON.stringify(feeds)
        renderFeeds(feeds)
    }

    async function syncFeed(feedId, button) {
        feedStatus.textContent = ''
        button.disabled = true
        try {
            const { feed } = await requestJSON(settingsUrl, {
                calendarFeedAction: 'sync',
                feedId,
            })
            replaceFeeds(feeds.map((item) => item.id === feed.id ? feed : item))
            feedStatus.textContent = 'Calendario sincronizado. Usa «Actualizar calendarios» en Reservas para ver los cambios.'
        } catch (error) {
            feedStatus.textContent = error.message || 'No se pudo sincronizar el calendario.'
        } finally {
            button.disabled = false
        }
    }

    async function removeFeed(feedId) {
        if (!window.confirm('¿Quitar este calendario importado?')) {
            return
        }
        feedStatus.textContent = ''
        try {
            await requestJSON(settingsUrl, {
                calendarFeedAction: 'delete',
                feedId,
            })
            replaceFeeds(feeds.filter((feed) => feed.id !== feedId))
            feedStatus.textContent = 'Calendario quitado. Usa «Actualizar calendarios» en Reservas para aplicar el cambio.'
        } catch (error) {
            feedStatus.textContent = error.message || 'No se pudo quitar el calendario.'
        }
    }

    if (feedList) {
        renderFeeds(feeds)
    }
})()
