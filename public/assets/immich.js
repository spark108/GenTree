function setupImmichGallery(editorForm = null, openPhotoCrop = null) {
    const dialog = $("#immichGallery");
    const searchForm = $("#immichSearch");
    const nameInput = searchForm.elements.name;
    const results = $("#immichPeople");
    const photos = $("#immichPhotos");
    const preview = $("#immichPreview");
    const previewImage = $("img", preview);
    const status = $("#immichStatus");
    const back = $("#immichBack");
    const more = $("#immichMore");
    const usePhoto = $("#useImmichPhoto");
    let request = null;
    let person = null;
    let nextPage = null;
    let previewBlob = null;
    let previewUrl = "";
    let view = "people";
    let openingCrop = false;

    const mediaPath = (size, id) => `/api/immich/media/${size}/${encodeURIComponent(id)}`;
    const setStatus = (message = "", isError = false) => {
        status.textContent = message;
        status.classList.toggle("form-error", isError);
    };
    const clearPreview = () => {
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = "";
        previewBlob = null;
        previewImage.removeAttribute("src");
        if (usePhoto) usePhoto.disabled = true;
    };
    const showView = (next) => {
        view = next;
        searchForm.hidden = view !== "people";
        results.hidden = view !== "people";
        photos.hidden = view !== "photos";
        more.hidden = view !== "photos" || nextPage === null;
        preview.hidden = view !== "preview";
        back.hidden = view === "people";
        back.textContent = view === "preview" ? "К фотографиям" : "К результатам поиска";
        if (view !== "preview") clearPreview();
        setStatus();
    };
    const load = async (message, fetchResult, render) => {
        request?.abort();
        const signal = (request = new AbortController()).signal;
        setStatus(message);
        try {
            const data = await fetchResult(signal);
            if (dialog.open && !signal.aborted) await render(data, signal);
        } catch (error) {
            if (dialog.open && !signal.aborted) setStatus(error.message, true);
        }
    };

    const imageButton = (label, detail, image, onClick) => {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "immich-tile";
        const thumbnail = document.createElement("img");
        thumbnail.src = treePath(image);
        thumbnail.alt = "";
        thumbnail.loading = "lazy";
        thumbnail.addEventListener("error", () => thumbnail.classList.add("unavailable"));
        const title = document.createElement("span");
        title.textContent = label;
        button.append(thumbnail, title);
        if (detail) {
            const description = document.createElement("small");
            description.textContent = detail;
            button.append(description);
        }
        button.addEventListener("click", onClick);
        return button;
    };

    const loadPreview = (photo) => {
        clearPreview();
        showView("preview");
        back.focus();
        load("Загружаем фотографию…", async (signal) => {
            const response = await fetch(treePath(mediaPath("preview", photo.id)), { signal });
            if (!response.ok) {
                const error = await response.json().catch(() => ({}));
                throw new Error(error.error || "Не удалось загрузить фотографию.");
            }
            return response.blob();
        }, async (blob, signal) => {
            previewUrl = URL.createObjectURL(blob);
            previewImage.src = previewUrl;
            try {
                await previewImage.decode();
            } catch {
                throw new Error("Не удалось прочитать фотографию.");
            }
            if (signal.aborted || !dialog.open) return;
            previewBlob = blob;
            if (usePhoto) usePhoto.disabled = false;
            setStatus(photo.date ? partialDateText(photo.date) : "");
        });
    };

    const loadPhotos = (page) => {
        const query = new URLSearchParams({ person: person.id, page });
        more.disabled = true;
        load("Ищем фотографии…", (signal) => api(`/api/immich/photos?${query}`, { signal }), (data) => {
            nextPage = data.next_page;
            photos.append(...data.photos.map((photo) => imageButton(
                photo.date ? partialDateText(photo.date) : "Открыть фото",
                "",
                mediaPath("thumbnail", photo.id),
                () => loadPreview(photo),
            )));
            setStatus(photos.childElementCount ? person.name : "Фотографии не найдены.");
            more.hidden = nextPage === null;
        }).finally(() => { more.disabled = false; });
    };

    const search = () => {
        const name = nameInput.value.trim();
        if (!name) return;
        results.replaceChildren();
        const query = new URLSearchParams({ name });
        load("Ищем людей…", (signal) => api(`/api/immich/people?${query}`, { signal }), (data) => {
            results.append(...data.people.map((match) => imageButton(
                match.name,
                match.birth_date ? partialDateText(match.birth_date) : "",
                mediaPath("face", match.id),
                () => {
                    person = match;
                    nextPage = null;
                    photos.replaceChildren();
                    showView("photos");
                    back.focus();
                    loadPhotos(1);
                },
            )));
            setStatus(data.people.length ? "Выберите человека." : "Люди не найдены. Попробуйте ввести только имя или фамилию.");
        });
    };

    const open = (firstName, lastName) => {
        request?.abort();
        results.replaceChildren();
        photos.replaceChildren();
        showView("people");
        nameInput.value = [firstName, lastName].filter(Boolean).join(" ").trim();
        dialog.showModal();
        if (nameInput.value) search();
    };
    if (editorForm) {
        $("#openImmichGallery").addEventListener("click", () => open(
            editorForm.elements.first_name.value,
            editorForm.elements.last_name.value,
        ));
    } else {
        $("#peopleTableBody").addEventListener("click", (event) => {
            const trigger = event.target.closest("[data-immich-person]");
            const entry = trigger && getPerson(trigger.dataset.immichPerson);
            if (entry) open(entry.first_name, entry.last_name);
        });
    }
    searchForm.addEventListener("submit", (event) => {
        event.preventDefault();
        search();
    });
    back.addEventListener("click", () => {
        request?.abort();
        showView(view === "preview" ? "photos" : "people");
        if (view === "people") nameInput.focus();
        else setStatus(person.name);
    });
    more.addEventListener("click", () => loadPhotos(nextPage));
    $("#closeImmichGallery").addEventListener("click", () => dialog.close());
    dialog.addEventListener("close", () => {
        if (dialog.open) return;
        request?.abort();
        clearPreview();
    });
    usePhoto?.addEventListener("click", async () => {
        if (!previewBlob || openingCrop) return;
        openingCrop = true;
        usePhoto.disabled = true;
        const blob = previewBlob;
        try {
            await openPhotoCrop(blob, () => {
                if (!dialog.open || previewBlob !== blob) return false;
                dialog.close();
            });
        } catch (error) {
            if (dialog.open && previewBlob === blob) setStatus(error.message, true);
        } finally {
            openingCrop = false;
            if (dialog.open && previewBlob) usePhoto.disabled = false;
        }
    });
}
