function setupPersonAi(form, person, identity) {
    const button = $("#fillPersonWithAi");
    const sourceInput = $("#personAiSource");
    const identityForm = $("#personIdentityForm");
    const identityDialog = $("#personIdentityEdit");
    const textFields = [
        "first_name", "last_name", "patronymic", "maiden_name", "gender", "birth_place",
        "death_place", "burial_place", "occupation", "bio",
    ];
    const relatedFields = ["father_id", "mother_id", "child_ids", "spouse_ids"];
    const dates = { birth_date: "birth", death_date: "death" };
    const collections = ["alternate_names", "titles"];
    const fields = ["is_deceased", ...textFields, ...Object.keys(dates), ...relatedFields, ...collections];
    let pending = false;

    function read(key) {
        if (dates[key]) return aiDateParts(form, dates[key]).map((field) => field.value).join("/");
        if (collections.includes(key)) return identity.entries[key].length;
        const field = form.elements[key];
        if (key === "is_deceased") return field.checked;
        if (field.multiple) return [...field.selectedOptions].map((option) => option.value).join(",");
        return field.value.trim();
    }

    function isEmpty(key, value) {
        if (dates[key]) return value.split("/").some((part) => !part);
        if (key === "gender") return !value || value === "other";
        return !value;
    }

    function apply(key, value, target) {
        if (key === "is_deceased") {
            if (form.elements.is_deceased.checked || value !== true) return false;
            form.elements.is_deceased.checked = true;
            form.elements.is_deceased.dispatchEvent(new Event("change", { bubbles: true }));
            return true;
        }
        if (dates[key]) {
            if (key === "death_date" && !form.elements.is_deceased.checked) return false;
            return applyAiDate(form, dates[key], value, target);
        }
        if (collections.includes(key)) return identity.addSuggestions(key, value);
        if (relatedFields.includes(key)) return applyAiRelationship(form, person, key, value);

        const field = form.elements[key];
        if (field.disabled || field.value === value) return false;
        field.value = value;
        return true;
    }

    function findField(target) {
        if (!target?.name || target.disabled || target.readOnly) return null;
        if (target.form === form) {
            const date = /^(birth|death)_(year|month|day)$/.exec(target.name);
            if (date) return `${date[1]}_date`;
            return fields.includes(target.name) ? target.name : null;
        }
        if (target.form !== identityForm || !identityDialog.open) return null;
        if (target.name === "name") return $("#personNameFields").disabled ? "title_name" : "alternate_name";
        if (target.name === "kind") return "name_kind";
        return ["granted_on", "revoked_on", "grant_place", "granted_by"].includes(target.name) ? target.name : null;
    }

    async function fill(key = "", target = null) {
        if (pending) return;
        const inDialog = target?.form === identityForm;
        const status = $(inDialog ? "#identityAiStatus" : "#personAiStatus");
        const sources = $(inDialog ? "#identityAiSources" : "#personAiSources");
        const snapshot = new Map(fields.map((field) => [field, read(field)]));
        const requestFields = key ? [key] : fields.filter((field) => isEmpty(field, snapshot.get(field)));
        const revision = identityForm.dataset.aiRevision;
        const targetValue = inDialog ? target.value : null;
        const sourceUrl = sourceInput?.value.trim() || "";
        const context = Object.fromEntries(
            ["first_name", "last_name", "patronymic", "maiden_name", "birth_place", "occupation"]
                .map((name) => [name, read(name)])
        );
        context.birth_date = composePartialDate(form, "birth");

        sources.replaceChildren();
        status.classList.remove("error");
        if (!requestFields.length) {
            status.textContent = "Все поля заполнены.";
            return;
        }
        if (!context.first_name && !context.last_name && !sourceUrl) {
            status.textContent = sourceInput
                ? "Укажите имя человека или ссылку на статью Википедии."
                : "Укажите имя или фамилию человека для поиска.";
            status.classList.add("error");
            return;
        }

        pending = button.disabled = true;
        status.textContent = "Ищу открытые источники…";
        try {
            const response = await api("/api/person/ai-fill", {
                method: "POST",
                body: JSON.stringify({
                    fields: requestFields,
                    person: context,
                    source_url: sourceUrl,
                    entry: inDialog ? Object.fromEntries(new FormData(identityForm)) : {},
                }),
            });
            if (inDialog && (!identityDialog.open || identityForm.dataset.aiRevision !== revision)) return;
            if ((sourceInput?.value.trim() || "") !== sourceUrl || Object.keys(context).some((field) => (
                field === "birth_date" ? composePartialDate(form, "birth") : read(field)
            ) !== context[field])) {
                status.textContent = "Данные о человеке изменились. Повторите поиск для обновлённой карточки.";
                return;
            }

            let count = 0;
            if (inDialog) {
                const value = response.values[key];
                if (target.value === targetValue && value != null && target.value !== value) {
                    target.value = value;
                    target.dispatchEvent(new Event("input", { bubbles: true }));
                    count = 1;
                }
            } else {
                for (const field of requestFields) {
                    const value = response.values[field];
                    if (value != null && read(field) === snapshot.get(field) && apply(field, value, target)) count++;
                }
                if (count) form.dispatchEvent(new Event("input", { bubbles: true }));
            }

            for (const source of response.sources) {
                const item = document.createElement("li");
                const link = document.createElement("a");
                link.href = source.url;
                link.textContent = source.title;
                link.target = "_blank";
                link.rel = "noopener noreferrer";
                item.append(link);
                sources.append(item);
            }
            status.textContent = count
                ? `Заполнено: ${count}. Проверьте данные перед сохранением.`
                : "Подходящих значений для заполнения не найдено.";
        } catch (error) {
            if (inDialog && (!identityDialog.open || identityForm.dataset.aiRevision !== revision)) return;
            status.textContent = error.message;
            status.classList.add("error");
        } finally {
            pending = button.disabled = false;
        }
    }

    button.addEventListener("click", () => fill());
    document.addEventListener("keydown", (event) => {
        if (!(event.ctrlKey || event.metaKey) || event.shiftKey || event.altKey
            || (event.code !== "KeyG" && event.key.toLowerCase() !== "g") || event.isComposing) return;
        const key = findField(event.target);
        if (!key) return;
        event.preventDefault();
        if (!event.repeat) fill(key, event.target);
    }, true);
}

function aiDateParts(form, prefix) {
    return ["year", "month", "day"].map((part) => form.elements[`${prefix}_${part}`]);
}

function applyAiDate(form, prefix, value, target) {
    const controls = aiDateParts(form, prefix);
    const current = controls.map((field) => field.value);
    const [year, month = "", day = ""] = value.split("-");
    const proposed = [year, month, day ? String(Number(day)) : ""];
    if (Number(year) < 1000) return false;
    const index = controls.indexOf(target);
    if (index >= 0 && !proposed[index]) return false;
    if (index < 0 && current.some((part, i) => part && proposed[i] && part !== proposed[i])) return false;

    const next = index < 0 ? current.map((part, i) => part || proposed[i]) : [...current];
    if (index >= 0) {
        next[index] = proposed[index];
        for (let i = 0; i < index; i++) {
            next[i] ||= proposed[i];
        }
    }
    if (next.every((part, i) => part === current[i])) return false;
    controls.forEach((field, i) => { field.value = next[i]; });
    try {
        composePartialDate(form, prefix, true);
    } catch {
        controls.forEach((field, i) => { field.value = current[i]; });
        return false;
    }
    return true;
}

function applyAiRelationship(form, person, key, value) {
    const field = form.elements[key];
    const normalizeName = (name) => name.toLocaleLowerCase("ru").replaceAll("ё", "е")
        .split(/[^\p{L}\p{N}]+/u).filter(Boolean).sort().join(" ");
    const parents = [Number(form.elements.father_id.value), Number(form.elements.mother_id.value), ...(form._otherParentIds || [])];
    const children = [...form.elements.child_ids.selectedOptions].map((option) => Number(option.value));
    const spouses = [...form.elements.spouse_ids.selectedOptions].map((option) => Number(option.value));
    const parent = key === "father_id" || key === "mother_id";
    const otherParents = parent ? parents.filter((id) => id !== Number(field.value)) : parents;
    const excluded = new Set(parent ? [...otherParents, ...children, ...spouses]
        : key === "child_ids" ? [...parents, ...spouses] : [...parents, ...children]);
    const matches = [];
    for (const name of Array.isArray(value) ? value : [value]) {
        const normalized = normalizeName(name);
        if (!normalized.includes(" ")) continue;
        const options = [...field.options].filter((option) => {
            const candidate = getPerson(Number(option.value));
            if (!candidate || candidate.id === person?.id || excluded.has(candidate.id)) return false;
            if (person && (parent ? wouldCreateParentCycle(candidate.id, person.id)
                : key === "child_ids" && wouldCreateParentCycle(person.id, candidate.id))) return false;
            return [fullName(candidate), shortName(candidate), `${candidate.first_name} ${candidate.maiden_name}`,
                ...candidate.alternate_names.map((entry) => entry.name)]
                .some((candidateName) => normalizeName(candidateName) === normalized);
        });
        if (options.length === 1) matches.push(options[0]);
    }
    if (!matches.length) return false;
    const current = [...field.selectedOptions].map((option) => option.value).join(",");
    if (field.multiple) {
        for (const option of field.options) option.selected = matches.includes(option);
    } else {
        field.value = matches[0].value;
    }
    return current !== [...field.selectedOptions].map((option) => option.value).join(",");
}
