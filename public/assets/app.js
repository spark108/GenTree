const state = {
    people: [],
    relationships: [],
    scale: 1,
    x: 0,
    y: 0,
    dragged: false,
    peopleFilter: "all",
    pendingDeleteId: null,
    pendingParentGhost: null,
    pendingSibling: null,
    pendingSpouse: null,
    treeRootId: null,
    pendingPhotoOriginal: null,
    pendingPhotoCropped: null,
    pendingPhotoOriginalUrl: "",
    photoCrop: null,
    currentAccount: null,
    archiveSettings: { main_branch_person_id: null, family_head_person_id: null },
    treeViewMode: "compact",
    showGhostCards: true,
    treeLineStyle: "orthogonal",
    treeSurnameFilter: "",
    hoveredTreePersonId: null,
    freePositions: new Map(),
    freeLayoutEditing: false,
};

const $ = (selector, root = document) => root.querySelector(selector);
const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
const route = document.body.dataset.route;
const treeId = Number(document.body.dataset.treeId);

function treePath(path, id = treeId) {
    const url = new URL(path, location.origin);
    url.searchParams.set("tree", id);
    return url.pathname + url.search + url.hash;
}

async function api(path, options = {}) {
    const request = { ...options, headers: { ...options.headers } };
    if (!(request.body instanceof FormData)) {
        request.headers = { "Content-Type": "application/json", ...request.headers };
    }
    const usesCsrf = path.startsWith("/api/trees/") || /^\/api\/(?:person|ai)(?:\/|$)/.test(path);
    if (usesCsrf && request.method && request.method !== "GET") {
        request.headers["X-CSRF-Token"] = $("#treeAccessForm input[name=csrf_token]").value;
    }
    const response = await fetch(treePath(path), request);
    if (response.status === 413) throw new Error("Запрос превышает допустимый размер.");
    const payload = await response.json();
    if (!response.ok) throw new Error(payload.error || "Не удалось выполнить запрос.");
    return payload;
}

async function loadData() {
    const data = await api("/api/tree");
    state.people = data.people.map((person) => ({ ...person, id: Number(person.id) }));
    state.relationships = data.relationships.map((relationship) => ({
        ...relationship,
        id: Number(relationship.id),
        person1_id: Number(relationship.person1_id),
        person2_id: Number(relationship.person2_id),
    }));
    state.currentAccount = data.current_account || null;
    state.archiveSettings = data.settings || state.archiveSettings;
    state.freePositions = new Map((data.free_positions || []).map((position) => [
        Number(position.person_id), { x: Number(position.x), y: Number(position.y) },
    ]));
}

function canEditArchive() {
    return document.body.dataset.treeEdit === "1";
}

function getPerson(id) {
    return state.people.find((person) => person.id === Number(id));
}

function relationsFor(id, type = null) {
    return state.relationships.filter((relation) =>
        (!type || relation.type === type) &&
        (relation.person1_id === Number(id) || relation.person2_id === Number(id))
    );
}

function parentsOf(id) {
    return state.relationships
        .filter((relation) => relation.type === "parent" && relation.person2_id === Number(id))
        .map((relation) => getPerson(relation.person1_id)).filter(Boolean);
}

function childrenOf(id) {
    return state.relationships
        .filter((relation) => relation.type === "parent" && relation.person1_id === Number(id))
        .map((relation) => getPerson(relation.person2_id)).filter(Boolean);
}

function spousesOf(id) {
    return state.relationships
        .filter((item) =>
            item.type === "spouse" && (item.person1_id === Number(id) || item.person2_id === Number(id))
        )
        .map((relation) =>
            getPerson(relation.person1_id === Number(id) ? relation.person2_id : relation.person1_id)
        )
        .filter(Boolean);
}

function surnameLinePeople(surname) {
    const selected = String(surname || "").trim().toLocaleLowerCase("ru");
    if (!selected) return state.people;
    const visibleIds = new Set();
    const hasSelectedMaleAncestor = (person, malePathOnly) => {
        const queue = parentsOf(person.id).map((parent) => ({
            person: parent,
            malePath: parent.gender === "male",
        }));
        const visited = new Set();
        while (queue.length) {
            const current = queue.shift();
            const key = `${current.person.id}:${current.malePath ? 1 : 0}`;
            if (visited.has(key)) continue;
            visited.add(key);
            if ((!malePathOnly || current.malePath)
                && current.person.gender === "male"
                && String(current.person.last_name || "").trim().toLocaleLowerCase("ru") === selected) {
                return true;
            }
            parentsOf(current.person.id).forEach((parent) => queue.push({
                person: parent,
                malePath: current.malePath && parent.gender === "male",
            }));
        }
        return false;
    };
    state.people
        .filter((person) => {
            if (person.gender !== "male"
                || String(person.last_name || "").trim().toLocaleLowerCase("ru") !== selected) return false;
            const continuesMaleLine = hasSelectedMaleAncestor(person, true);
            const descendsFromSelectedLine = hasSelectedMaleAncestor(person, false);
            return continuesMaleLine || !descendsFromSelectedLine;
        })
        .forEach((man) => {
            visibleIds.add(man.id);
            spousesOf(man.id)
                .filter((spouse) => spouse.gender === "female")
                .forEach((wife) => visibleIds.add(wife.id));
            childrenOf(man.id).forEach((child) => visibleIds.add(child.id));
        });
    return state.people.filter((person) => visibleIds.has(person.id));
}

function completion(person) {
    const fields = ["first_name", "patronymic", "last_name", "birth_date", "birth_place", "occupation", "bio", "photo_path"];
    const completed = fields.filter((field) => String(person[field] || "").trim()).length;
    return Math.round((completed / fields.length) * 100);
}

function initials(person) {
    return `${person.first_name?.[0] || ""}${person.last_name?.[0] || ""}`.toUpperCase();
}

function year(value) {
    return value ? String(value).slice(0, 4) : "";
}

function partialDateText(value) {
    if (!value) return "";
    const [dateYear, month, day] = String(value).split("-");
    if (!month) return dateYear;
    const monthNames = [
        "", "января", "февраля", "марта", "апреля", "мая", "июня",
        "июля", "августа", "сентября", "октября", "ноября", "декабря",
    ];
    if (!day) {
        const nominative = [
            "", "январь", "февраль", "март", "апрель", "май", "июнь",
            "июль", "август", "сентябрь", "октябрь", "ноябрь", "декабрь",
        ];
        return `${nominative[Number(month)]} ${dateYear}`;
    }
    return `${Number(day)} ${monthNames[Number(month)]} ${dateYear}`;
}

function partialDateIsAfter(first, second) {
    if (!first || !second) return false;
    const left = String(first).split("-").map(Number);
    const right = String(second).split("-").map(Number);
    if (left[0] !== right[0]) return left[0] > right[0];
    if (left.length < 2 || right.length < 2) return false;
    if (left[1] !== right[1]) return left[1] > right[1];
    if (left.length < 3 || right.length < 3) return false;
    return left[2] > right[2];
}

function setPartialDateFields(form, prefix, value) {
    const [dateYear = "", month = "", day = ""] = String(value || "").split("-");
    form.elements[`${prefix}_year`].value = dateYear ? Number(dateYear) : "";
    form.elements[`${prefix}_month`].value = month;
    form.elements[`${prefix}_day`].value = day ? Number(day) : "";
}

function composePartialDate(form, prefix, strict = false) {
    const yearValue = String(form.elements[`${prefix}_year`].value || "").trim();
    const monthValue = String(form.elements[`${prefix}_month`].value || "").trim();
    const dayValue = String(form.elements[`${prefix}_day`].value || "").trim();
    if (!yearValue && !monthValue && !dayValue) return "";
    if (!/^\d{4}$/.test(yearValue)) {
        if (strict) throw new Error(`Укажите год ${prefix === "birth" ? "рождения" : "смерти"} четырьмя цифрами.`);
        return "";
    }
    if (dayValue && !monthValue) {
        if (strict) throw new Error("Чтобы указать день, выберите месяц.");
        return yearValue;
    }
    if (!monthValue) return yearValue;
    if (!dayValue) return `${yearValue}-${monthValue}`;

    const day = Number(dayValue);
    const month = Number(monthValue);
    const yearNumber = Number(yearValue);
    const date = new Date(Date.UTC(yearNumber, month - 1, day));
    const valid = date.getUTCFullYear() === yearNumber && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
    if (!valid) {
        if (strict) throw new Error("Указанной календарной даты не существует.");
        return `${yearValue}-${monthValue}`;
    }
    return `${yearValue}-${monthValue}-${String(day).padStart(2, "0")}`;
}

function yearsText(person) {
    const start = partialDateText(person.birth_date) || "дата неизвестна";
    const end = partialDateText(person.death_date) || (isDeceased(person) ? "дата неизвестна" : "н. в.");
    return `${start} — ${end}`;
}

function treeYearsText(person) {
    const start = partialDateText(person.birth_date) || "?";
    const end = partialDateText(person.death_date) || (isDeceased(person) ? "?" : "н. в.");
    return `${start} — ${end}`;
}

function fullName(person) {
    return [person.last_name, person.first_name, person.patronymic].filter(Boolean).join(" ");
}

function shortName(person) {
    return [person?.first_name, person?.last_name].filter(Boolean).join(" ") || "?";
}

function isDeceased(person) {
    return Number(person.is_deceased) === 1 || person.is_deceased === true;
}

function personAvatar(person, className = "") {
    if (person.photo_path) {
        return `<span class="${className} person-photo"><img src="${escapeHtml(person.photo_path)}" alt=""></span>`;
    }
    return `<span class="${className} accent-${person.accent}">${initials(person)}</span>`;
}

function escapeHtml(value) {
    const node = document.createElement("span");
    node.textContent = String(value ?? "");
    return node.innerHTML;
}

function plural(number, forms) {
    const n = Math.abs(number) % 100;
    const n1 = n % 10;
    if (n > 10 && n < 20) return forms[2];
    if (n1 > 1 && n1 < 5) return forms[1];
    if (n1 === 1) return forms[0];
    return forms[2];
}

function notify(message, error = false) {
    const toast = $("#toast");
    if (!toast) return;
    toast.textContent = message;
    toast.classList.toggle("error", error);
    toast.classList.add("show");
    setTimeout(() => toast.classList.remove("show"), 2400);
}

function setupMenu() {
    const button = $("#mobileMenuButton");
    const nav = $(".main-nav");
    if (!button || !nav) return;
    const setOpen = (open) => {
        nav.classList.toggle("open", open);
        button.setAttribute("aria-expanded", String(open));
        button.setAttribute("aria-label", open ? "Закрыть меню" : "Открыть меню");
        button.textContent = open ? "×" : "☰";
    };
    button.addEventListener("click", () => {
        setOpen(!nav.classList.contains("open"));
    });
    nav.addEventListener("click", (event) => {
        if (event.target.closest("a")) setOpen(false);
    });
    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") setOpen(false);
    });
    window.addEventListener("resize", () => {
        if (getComputedStyle(button).display === "none") setOpen(false);
    });
}

function setupTreeSwitcher() {
    const menu = $("#treeSwitcher");
    const summary = $("summary", menu);
    const dialog = $("#treeAccessDialog");
    const form = $("#treeAccessForm");
    const title = $("#treeAccessTitle");
    const errorMessage = $("#treeAccessError");
    const publicAccess = $("#publicTreeAccessField");
    const memberList = $("#treeMemberList");
    const addMember = $("#addTreeMember");
    const submit = $("#saveTreeAccess");
    const deleteTree = $("#deleteTree");
    let accounts = [];
    let editing = false;

    function updateVisibility() {
        publicAccess.hidden = form.elements.visibility.value !== "public";
    }

    function updateMemberOptions() {
        const selects = $$('select[name="member_id"]', memberList);
        const selected = new Set(selects.map((select) => select.value).filter(Boolean));
        for (const select of selects) {
            for (const option of select.options) {
                option.disabled = selected.has(option.value) && option.value !== select.value;
            }
        }
        addMember.disabled = selects.length >= accounts.length;
    }

    function addMemberRow(member) {
        const row = $("#treeMemberRow").content.firstElementChild.cloneNode(true);
        const select = $('select[name="member_id"]', row);
        for (const account of accounts) {
            select.add(new Option(account.username, account.id));
        }
        if (member) {
            select.value = member.account_id;
            $('select[name="member_access"]', row).value = member.access;
        }
        select.addEventListener("change", updateMemberOptions);
        $("button", row).addEventListener("click", () => {
            row.remove();
            updateMemberOptions();
            addMember.focus();
        });
        memberList.append(row);
        return select;
    }

    async function openForm(button, isEditing) {
        button.disabled = true;
        try {
            const data = await api(isEditing ? `/api/trees/${treeId}` : "/api/trees/new");
            editing = isEditing;
            accounts = data.accounts;
            form.reset();
            title.textContent = editing ? "Параметры дерева" : "Создать дерево";
            submit.textContent = editing ? "Сохранить" : "Создать";
            if (deleteTree) deleteTree.hidden = !editing;
            if (data.tree) {
                form.elements.name.value = data.tree.name;
                form.elements.visibility.value = data.tree.visibility;
                form.elements.public_access.value = data.tree.public_access;
                $("#confirmTreeDeleteText").textContent = `Дерево «${data.tree.name}» будет удалено вместе со всеми людьми, связями и фотографиями. Удаление необратимо.`;
            }
            memberList.replaceChildren();
            for (const member of data.tree?.members ?? []) addMemberRow(member);
            $("#treeMembersEmpty").hidden = accounts.length !== 0;
            addMember.hidden = accounts.length === 0;
            errorMessage.textContent = "";
            updateMemberOptions();
            updateVisibility();
            menu.open = false;
            dialog.showModal();
        } catch (error) {
            notify(error.message, true);
        } finally {
            button.disabled = false;
        }
    }

    $("#createTree").addEventListener("click", (event) => openForm(event.currentTarget, false));
    $("#editTree")?.addEventListener("click", (event) => openForm(event.currentTarget, true));
    if (deleteTree) setupTreeDeletion(deleteTree, menu.dataset.switchPath);
    $("#setPrimaryTree")?.addEventListener("click", async (event) => {
        const button = event.currentTarget;
        button.disabled = true;
        try {
            await api("/api/trees/primary", {
                method: "PUT",
                body: JSON.stringify({ tree_id: treeId }),
            });
            location.href = menu.dataset.switchPath;
        } catch (error) {
            notify(error.message, true);
            button.disabled = false;
        }
    });
    document.addEventListener("click", (event) => {
        if (menu.open && !menu.contains(event.target)) menu.open = false;
    });
    menu.addEventListener("keydown", (event) => {
        if (event.key !== "Escape" || !menu.open) return;
        menu.open = false;
        summary.focus();
    });
    for (const button of $$("[data-close-tree-access]", dialog)) {
        button.addEventListener("click", () => dialog.close());
    }
    dialog.addEventListener("close", () => summary.focus());
    form.elements.visibility.addEventListener("change", updateVisibility);
    addMember.addEventListener("click", () => {
        const select = addMemberRow();
        updateMemberOptions();
        select.focus();
    });
    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (submit.disabled) return;
        submit.disabled = true;
        if (deleteTree) deleteTree.disabled = true;
        errorMessage.textContent = "";
        const members = $$(".tree-member-row", memberList).map((row) => ({
            account_id: Number($('select[name="member_id"]', row).value),
            access: $('select[name="member_access"]', row).value,
        }));
        try {
            const saved = await api(editing ? `/api/trees/${treeId}` : "/api/trees/new", {
                method: editing ? "PUT" : "POST",
                body: JSON.stringify({
                    name: form.elements.name.value,
                    visibility: form.elements.visibility.value,
                    public_access: form.elements.public_access.value,
                    members,
                }),
            });
            const path = editing ? location.pathname + location.search + location.hash : "/tree";
            location.href = treePath(path, saved.id);
        } catch (error) {
            errorMessage.textContent = error.message;
        } finally {
            submit.disabled = false;
            if (deleteTree) deleteTree.disabled = false;
        }
    });
}

function setupTreeDeletion(button, switchPath) {
    const dialog = $("#confirmTreeDelete");
    const cancel = $("#cancelTreeDelete");
    const confirm = $("#applyTreeDelete");
    const errorMessage = $("#confirmTreeDeleteError");

    button.addEventListener("click", () => {
        errorMessage.hidden = true;
        dialog.showModal();
    });
    cancel.addEventListener("click", () => dialog.close());
    dialog.addEventListener("cancel", (event) => {
        if (confirm.disabled) event.preventDefault();
    });
    confirm.addEventListener("click", async () => {
        confirm.disabled = true;
        cancel.disabled = true;
        errorMessage.hidden = true;
        try {
            await api(`/api/trees/${treeId}`, { method: "DELETE" });
            location.replace(`${switchPath}?tree_deleted=1`);
        } catch (error) {
            errorMessage.textContent = error.message;
            errorMessage.hidden = false;
            confirm.disabled = false;
            cancel.disabled = false;
        }
    });
}

function computeGenerations(people = state.people) {
    const allowedIds = new Set(people.map((person) => person.id));
    const level = new Map(people.map((person) => [person.id, 0]));
    const relationships = state.relationships.filter((relation) =>
        allowedIds.has(relation.person1_id) && allowedIds.has(relation.person2_id)
    );
    for (let pass = 0; pass < people.length; pass += 1) {
        let changed = false;
        relationships.filter((relation) => relation.type === "parent").forEach((relation) => {
            const next = Math.min(people.length, (level.get(relation.person1_id) || 0) + 1);
            if (next > (level.get(relation.person2_id) || 0)) {
                level.set(relation.person2_id, next);
                changed = true;
            }
        });
        relationships.filter((relation) => relation.type === "spouse").forEach((relation) => {
            const shared = Math.max(level.get(relation.person1_id) || 0, level.get(relation.person2_id) || 0);
            if (shared !== level.get(relation.person1_id)) { level.set(relation.person1_id, shared); changed = true; }
            if (shared !== level.get(relation.person2_id)) { level.set(relation.person2_id, shared); changed = true; }
        });
        if (!changed) break;
    }
    const generations = [];
    people.forEach((person) => {
        const personLevel = level.get(person.id) || 0;
        if (!generations[personLevel]) generations[personLevel] = [];
        generations[personLevel].push(person);
    });
    return generations.filter(Boolean);
}

function renderDashboard() {
    const generations = computeGenerations().length;
    const alive = state.people.filter((person) => !isDeceased(person)).length;
    const average = state.people.length
        ? Math.round(state.people.reduce((sum, person) => sum + completion(person), 0) / state.people.length)
        : 0;
    const missingPhotos = state.people.filter((person) => !person.photo_path);
    const missingPatronymics = state.people.filter((person) => !person.patronymic);
    const missingDates = state.people.filter((person) => !person.birth_date);
    const missingPlaces = state.people.filter((person) => !person.birth_place);
    const isolated = state.people.filter((person) => relationsFor(person.id).length === 0);
    const chronology = state.people.filter((person) => partialDateIsAfter(person.birth_date, person.death_date));

    $("#statsGrid").innerHTML = [
        ["Людей в архиве", state.people.length, "Все сохранённые записи", "◌"],
        ["Поколений", generations, "От старших к младшим", "⌁"],
        ["Сейчас с нами", alive, `${state.people.length - alive} в семейной памяти`, "♡"],
        ["Заполненность", `${average}%`, average >= 80 ? "Архив в отличном состоянии" : "Есть что дополнить", "✓"],
    ].map(([label, value, caption, icon]) => `
        <article class="stat-card"><span class="stat-icon">${icon}</span><p>${label}</p><strong>${value}</strong><small>${caption}</small></article>
    `).join("");

    const issues = [
        { label: "Нет фотографии", people: missingPhotos, tone: "amber" },
        { label: "Не указано отчество", people: missingPatronymics, tone: "lavender" },
        { label: "Не указана дата рождения", people: missingDates, tone: "rose" },
        { label: "Не указано место рождения", people: missingPlaces, tone: "blue" },
        { label: "Нет семейных связей", people: isolated, tone: "lavender" },
        { label: "Ошибка в датах жизни", people: chronology, tone: "red" },
    ];
    $("#scoreRing").style.setProperty("--score", `${average * 3.6}deg`);
    $("#scoreRing strong").textContent = `${average}%`;
    $("#issuesList").innerHTML = issues.map((issue) => `
        <a class="issue-row" href="${treePath(`/people?filter=${issue.people.length ? "incomplete" : "all"}`)}">
            <i class="${issue.tone}"></i><span><strong>${issue.label}</strong><small>${issue.people.length ? issue.people.slice(0, 3).map((person) => person.first_name).join(", ") : "Ошибок не найдено"}</small></span>
            <b>${issue.people.length}</b><em>→</em>
        </a>
    `).join("");

    const recent = [...state.people]
        .sort((a, b) => (b.birth_date || "").localeCompare(a.birth_date || ""))
        .slice(0, 5);
    $("#recentPeople").innerHTML = recent.map((person) => `
        <${canEditArchive() ? `a href="${treePath(`/people/${person.id}/edit`)}"` : "span"} class="recent-person">
            ${personAvatar(person, "mini-avatar")}
            <span><strong>${escapeHtml(fullName(person))}</strong><small>${yearsText(person)} · ${escapeHtml(person.occupation || "Сведения не заполнены")}</small></span>
            <em>${completion(person)}%</em>
        </${canEditArchive() ? "a" : "span"}>
    `).join("");
}

const identityLists = {
    alternate_names: {
        endpoint: "alternate-names",
        editor: "#editorAlternateNames",
        empty: "#alternateNamesEmpty",
        add: "Добавить имя",
        edit: "Изменить имя",
        label: "Вариант имени",
    },
    titles: {
        endpoint: "titles",
        editor: "#editorPersonTitles",
        empty: "#personTitlesEmpty",
        add: "Добавить титул",
        edit: "Изменить титул",
        label: "Название титула",
    },
};

const nameKindLabels = {
    other: "Другой вариант",
    original: "Оригинальное написание",
    nickname: "Прозвище",
    pseudonym: "Псевдоним",
    former: "Прежнее имя",
};

function hasPersonIdentity(person) {
    return Boolean(person?.alternate_names?.length || person?.titles?.length);
}

function activePersonTitle(person) {
    const today = new Date().toISOString().slice(0, 10);
    return person.titles?.find((title) =>
        !partialDateIsAfter(title.granted_on, today)
        && (!title.revoked_on || partialDateIsAfter(title.revoked_on, today))
    )?.name || "";
}

function renderIdentityEntries(list, collection, entries, editable = false) {
    list.innerHTML = entries.map((entry, index) => {
        const details = collection === "alternate_names"
            ? [nameKindLabels[entry.kind]]
            : [
                entry.granted_on && `Присвоение — ${partialDateText(entry.granted_on)}`,
                entry.revoked_on && `Снятие — ${partialDateText(entry.revoked_on)}`,
                entry.grant_place && `Место присвоения — ${entry.grant_place}`,
                entry.granted_by && `Кем присвоен — ${entry.granted_by}`,
            ];
        return `
            <li class="person-identity-entry">
                <div>
                    <strong>${escapeHtml(entry.name)}</strong>
                    ${details.filter(Boolean).map((detail) => `<small>${escapeHtml(detail)}</small>`).join("")}
                </div>
                ${editable ? `<button class="button ghost" type="button" data-identity-index="${index}" aria-label="${identityLists[collection].edit}">Изменить</button>` : ""}
            </li>
        `;
    }).join("");
}

function showPersonIdentity(person) {
    if (!person || !hasPersonIdentity(person)) return;
    $("#personIdentityViewName").textContent = fullName(person);
    $("#viewNamesGroup").hidden = !person.alternate_names.length;
    $("#viewTitlesGroup").hidden = !person.titles.length;
    renderIdentityEntries($("#viewAlternateNames"), "alternate_names", person.alternate_names);
    renderIdentityEntries($("#viewPersonTitles"), "titles", person.titles);
    $("#personIdentityView").showModal();
}

const personAiTemplate = {
    first_name: "",
    patronymic: "",
    last_name: "",
    maiden_name: "",
    gender: "other",
    birth_date: null,
    birth_place: "",
    is_deceased: false,
    death_date: null,
    death_place: "",
    burial_place: "",
    occupation: "",
    bio: "",
    alternate_names: [{ name: "", kind: "other" }],
    titles: [{ name: "", granted_on: null, revoked_on: null, grant_place: "", granted_by: "" }],
};

function personAiPrompt() {
    return [
        "Заполни данные одного человека для GenTree по сведениям, которые я предоставлю. Верни один JSON-объект по образцу ниже.",
        "Имя и фамилия обязательны. Используй только подтверждённые сведения и ключи из образца. Неизвестный текст оставь пустой строкой, неизвестную дату — null.",
        "Формат дат — ГГГГ, ГГГГ-ММ или ГГГГ-ММ-ДД. Для gender используй male, female или other. Укажи true в is_deceased, если смерть подтверждена, и false в остальных случаях.",
        "Допустимые kind для вариантов имени: original (оригинальное написание), nickname (прозвище), pseudonym (псевдоним), former (прежнее имя), other (другой вариант).",
        "Элементы списков в образце показывают набор полей. При отсутствии сведений используй пустой список. В bio запиши краткую биографию до 500 символов.",
        "",
        JSON.stringify(personAiTemplate, null, 2),
    ].join("\n");
}

async function copyPersonText(field, status) {
    try {
        await navigator.clipboard.writeText(field.value);
        status.textContent = "Скопировано.";
    } catch {
        field.hidden = false;
        field.focus();
        field.select();
        status.textContent = document.execCommand("copy")
            ? "Скопировано."
            : "Текст выделен. Чтобы скопировать его, нажмите Ctrl+C или ⌘C.";
    }
}

function setupPersonTransfer() {
    const exportDialog = $("#personExportDialog");
    if (!exportDialog) return;
    const exportText = $("#personExportText");
    const exportStatus = $("#personExportStatus");
    const importDialog = $("#personImportDialog");
    let exporting = false;

    document.addEventListener("click", async (event) => {
        const button = event.target.closest("[data-person-export]");
        if (!button || exporting || exportDialog.open) return;
        const person = getPerson(button.dataset.personExport);
        if (!person) return;
        exporting = button.disabled = true;
        try {
            const data = await api(`/api/person/${person.id}/export`);
            $("#personExportName").textContent = fullName(person);
            exportText.value = JSON.stringify(data, null, 2);
            exportStatus.textContent = "";
            exportDialog.showModal();
        } catch (error) {
            notify(error.message, true);
        } finally {
            exporting = button.disabled = false;
        }
    });
    $("#copyPersonJson").addEventListener("click", () => copyPersonText(exportText, exportStatus));

    if (!importDialog) return;
    const form = $("#personImportForm");
    const submit = $("#personImportSubmit");
    const errorMessage = $("#personImportError");
    const promptText = $("#personPromptText");
    const promptStatus = $("#personPromptStatus");
    const closeButtons = $$("[data-close-person-import]", importDialog);
    let targetId = 0;

    document.addEventListener("click", (event) => {
        const button = event.target.closest("[data-person-import]");
        if (!button) return;
        targetId = Number(button.dataset.personImport) || 0;
        const person = targetId ? getPerson(targetId) : null;
        if (targetId && !person) return;
        form.reset();
        errorMessage.hidden = promptText.hidden = true;
        promptStatus.textContent = "";
        $("#personImportHeading").textContent = person ? "Замена данных" : "Импорт человека";
        $("#personImportSummary").textContent = person
            ? `Текстовые данные карточки «${fullName(person)}» будут заменены. Пропущенные поля очистятся.`
            : "Из JSON будет создана новая карточка в выбранном дереве.";
        submit.textContent = person ? "Заменить данные" : "Импортировать";
        submit.classList.toggle("danger-button", Boolean(person));
        submit.classList.toggle("primary", !person);
        importDialog.showModal();
    });
    $("#copyPersonPrompt").addEventListener("click", () => {
        promptText.value = personAiPrompt();
        copyPersonText(promptText, promptStatus);
    });
    closeButtons.forEach((button) => button.addEventListener("click", () => importDialog.close()));
    importDialog.addEventListener("cancel", (event) => {
        if (submit.disabled) event.preventDefault();
    });
    form.elements.person_json.addEventListener("input", () => { errorMessage.hidden = true; });
    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (submit.disabled) return;
        const json = form.elements.person_json.value.trim();
        submit.disabled = true;
        closeButtons.forEach((button) => { button.disabled = true; });
        errorMessage.hidden = true;
        try {
            if (!json) throw new Error("Вставьте JSON с данными человека.");
            if (new Blob([json]).size > Number(form.dataset.maxBytes)) {
                throw new Error("Объём JSON превышает 8 МБ.");
            }
            const saved = await api(targetId ? `/api/person/${targetId}/import` : "/api/person/import", {
                method: targetId ? "PUT" : "POST",
                headers: { "Content-Type": "text/plain; charset=utf-8" },
                body: json,
            });
            location.href = treePath(`/people/${saved.id}/edit?imported=1`);
        } catch (error) {
            errorMessage.textContent = error.message;
            errorMessage.hidden = false;
            submit.disabled = false;
            closeButtons.forEach((button) => { button.disabled = false; });
        }
    });
}

function renderPeople() {
    const query = ($("#peopleSearch")?.value || "").trim().toLocaleLowerCase("ru");
    const sort = $("#peopleSort")?.value || "name";
    let people = state.people.filter((person) => {
        const matchesSearch = [
            person.first_name, person.patronymic, person.last_name, person.maiden_name,
            person.birth_place, person.death_place, person.burial_place,
            ...person.alternate_names.map((entry) => entry.name),
            ...person.titles.map((entry) => entry.name),
        ].join(" ").toLocaleLowerCase("ru").includes(query);
        const matchesFilter = state.peopleFilter === "all"
            || (state.peopleFilter === "alive" && !isDeceased(person))
            || (state.peopleFilter === "deceased" && isDeceased(person))
            || (state.peopleFilter === "incomplete" && completion(person) < 100);
        return matchesSearch && matchesFilter;
    });

    people.sort((a, b) => {
        if (sort === "oldest") return (a.birth_date || "9999").localeCompare(b.birth_date || "9999");
        if (sort === "youngest") return (b.birth_date || "").localeCompare(a.birth_date || "");
        return fullName(a).localeCompare(fullName(b), "ru");
    });

    $("#peopleTotal").textContent = `${state.people.length} ${plural(state.people.length, ["семейная", "семейные", "семейных"])}`;
    $("#peopleTableBody").innerHTML = people.map((person) => {
        const relationCount = relationsFor(person.id).length;
        const genderLabel = person.gender === "male" ? "М" : (person.gender === "female" ? "Ж" : "—");
        const genderTitle = person.gender === "male" ? "Мужской" : (person.gender === "female" ? "Женский" : "Не указан");
        const title = activePersonTitle(person);
        const occupation = person.occupation || (title ? "" : "Занятие не указано");
        const personSummary = `${personAvatar(person, "table-avatar")}<span>
            <strong>${escapeHtml(fullName(person))}</strong>
            ${title ? `<small class="person-title-summary">${escapeHtml(title)}</small>` : ""}
            ${occupation ? `<small>${escapeHtml(occupation)}</small>` : ""}
        </span>`;
        const personCell = canEditArchive()
            ? `<a class="person-cell" href="${treePath(`/people/${person.id}/edit`)}">${personSummary}</a>`
            : `<span class="person-cell">${personSummary}</span>`;
        const identityButton = hasPersonIdentity(person)
            ? `<button class="identity-details-button" type="button" data-show-person-identity="${person.id}">Имена и титулы</button>`
            : "";
        const editorActions = canEditArchive()
            ? `<a href="${treePath(`/people/${person.id}/edit`)}" aria-label="Редактировать ${escapeHtml(fullName(person))}">✎</a><button type="button" data-delete="${person.id}" aria-label="Удалить ${escapeHtml(fullName(person))}">×</button>`
            : "";
        const exportButton = `<button class="person-export-button" type="button" data-person-export="${person.id}" title="Экспорт JSON" aria-label="Экспорт JSON">JSON</button>`;
        const readerMark = identityButton || editorActions ? "" : '<span class="reader-mark">Только чтение</span>';
        const immichButton = $("#immichGallery")
            ? `<button class="identity-details-button" type="button" data-immich-person="${person.id}">Фото в Immich</button>`
            : "";
        const actions = `<div class="row-actions">${readerMark}${identityButton}${immichButton}${exportButton}${editorActions}</div>`;
        return `
            <tr>
                <td>${personCell}</td>
                <td><span class="gender-badge gender-${person.gender}" title="${genderTitle}">${genderLabel}</span></td>
                <td><span class="table-main">${yearsText(person)}</span><small>${isDeceased(person) ? "В семейной памяти" : "Живёт сейчас"}</small></td>
                <td><span class="table-main">${escapeHtml(person.birth_place || "Не указано")}</span><small>место рождения</small></td>
                <td><span class="relation-count">${relationCount}</span><small>${plural(relationCount, ["связь", "связи", "связей"])}</small></td>
                <td>${actions}</td>
            </tr>
        `;
    }).join("");
    $("#peopleEmpty").hidden = people.length > 0;
    $$("[data-delete]").forEach((button) => button.addEventListener("click", () => askDelete(Number(button.dataset.delete))));
}

function setupPeople() {
    const urlFilter = new URLSearchParams(location.search).get("filter");
    if (["all", "alive", "deceased", "incomplete"].includes(urlFilter)) {
        state.peopleFilter = urlFilter;
    }
    $$("[data-filter]").forEach((button) => {
        button.classList.toggle("active", button.dataset.filter === state.peopleFilter);
        button.addEventListener("click", () => {
            state.peopleFilter = button.dataset.filter;
            $$("[data-filter]").forEach((item) => item.classList.toggle("active", item === button));
            renderPeople();
        });
    });
    $("#peopleSearch")?.addEventListener("input", renderPeople);
    $("#peopleSort")?.addEventListener("change", renderPeople);
    $("#peopleTableBody").addEventListener("click", (event) => {
        const button = event.target.closest("[data-show-person-identity]");
        if (button) showPersonIdentity(getPerson(button.dataset.showPersonIdentity));
    });
    if ($("#immichGallery")) setupImmichGallery();
    renderPeople();
}

function askDelete(id) {
    const person = getPerson(id);
    if (!person) return;
    state.pendingDeleteId = id;
    $("#confirmText").textContent = `${person.first_name} ${person.patronymic || ""} ${person.last_name} будет удалён(а) вместе со всеми семейными связями.`.replace(/\s+/g, " ");
    $("#confirmDialog").showModal();
}

async function performDelete() {
    if (!state.pendingDeleteId) return;
    try {
        await api(`/api/person/${state.pendingDeleteId}`, { method: "DELETE" });
        state.people = state.people.filter((person) => person.id !== state.pendingDeleteId);
        state.relationships = state.relationships.filter((relation) =>
            relation.person1_id !== state.pendingDeleteId && relation.person2_id !== state.pendingDeleteId
        );
        $("#confirmDialog").close();
        state.pendingDeleteId = null;
        if (route === "editor") {
            location.href = treePath("/people?deleted=1");
            return;
        }
        renderPeople();
        notify("Запись и семейные связи удалены");
    } catch (error) {
        notify(error.message, true);
    }
}

function setupConfirmDialog() {
    $("#cancelDelete")?.addEventListener("click", () => $("#confirmDialog").close());
    $("#confirmDelete")?.addEventListener("click", performDelete);
}

function setupParentChooser() {
    const dialog = $("#parentChooserDialog");
    if (!dialog) return;
    $("#closeParentChooser").addEventListener("click", () => dialog.close());
    $("#addNewParent").addEventListener("click", () => {
        const ghost = state.pendingParentGhost;
        if (!ghost) return;
        const params = new URLSearchParams({ role: ghost.role, child: String(ghost.child.id) });
        if (ghost.siblingGender) {
            params.set("then", "sibling");
            params.set("sibling_gender", ghost.siblingGender);
            params.set("sibling_of", String(ghost.child.id));
        }
        location.href = treePath(`/people/new?${params}`);
    });
    $("#chooseExistingParent").addEventListener("click", chooseExistingParent);
    dialog.addEventListener("close", () => {
        state.pendingParentGhost = null;
        $("#parentChooserError").textContent = "";
    });
}

function setupSpouseChooser() {
    const dialog = $("#spouseChooserDialog");
    if (!dialog) return;
    const close = () => dialog.close();
    $("#closeSpouseChooser").addEventListener("click", close);
    $("#addNewSpouse").addEventListener("click", () => {
        const pending = state.pendingSpouse;
        if (!pending) return;
        const params = new URLSearchParams({ spouse_of: String(pending.person.id) });
        if (pending.expectedGender) params.set("gender", pending.expectedGender);
        location.href = treePath(`/people/new?${params}`);
    });
    $("#chooseExistingSpouse").addEventListener("click", chooseExistingSpouse);
    dialog.addEventListener("close", () => {
        state.pendingSpouse = null;
        $("#spouseChooserError").textContent = "";
    });
}

function openSpouseChooser(person) {
    const dialog = $("#spouseChooserDialog");
    if (!dialog) return;
    const expectedGender = person.gender === "male" ? "female" : (person.gender === "female" ? "male" : "");
    const relationLabel = person.gender === "male" ? "жену" : (person.gender === "female" ? "мужа" : "супруга или супругу");
    const spouseIds = new Set(spousesOf(person.id).map((spouse) => spouse.id));
    const candidates = state.people
        .filter((candidate) => candidate.id !== person.id
            && !spouseIds.has(candidate.id)
            && (!expectedGender || candidate.gender === expectedGender))
        .sort((left, right) => fullName(left).localeCompare(fullName(right), "ru"));
    state.pendingSpouse = { person, expectedGender };
    $("#spouseChooserTitle").textContent = `Указать ${relationLabel}`;
    $("#spouseChooserCopy").textContent = `Для ${fullName(person)} можно выбрать существующего человека или создать новую запись.`;
    $("#spouseCandidateSelect").innerHTML = candidates.length
        ? `<option value="">Выберите из списка</option>${candidates.map((candidate) =>
            `<option value="${candidate.id}">${escapeHtml(fullName(candidate))} · ${year(candidate.birth_date) || "?"}</option>`
        ).join("")}`
        : '<option value="">Подходящих людей пока нет</option>';
    $("#chooseExistingSpouse").disabled = candidates.length === 0;
    $("#spouseChooserError").textContent = "";
    dialog.showModal();
    $("#spouseCandidateSelect").focus();
}

async function chooseExistingSpouse() {
    const pending = state.pendingSpouse;
    const spouseId = Number($("#spouseCandidateSelect").value);
    const button = $("#chooseExistingSpouse");
    if (!pending || !spouseId) {
        $("#spouseChooserError").textContent = "Выберите человека из списка.";
        return;
    }
    button.disabled = true;
    try {
        await api("/api/relationship", {
            method: "POST",
            body: JSON.stringify({ type: "spouse", person1_id: pending.person.id, person2_id: spouseId }),
        });
        location.reload();
    } catch (error) {
        $("#spouseChooserError").textContent = error.message;
        button.disabled = false;
    }
}

function openParentChooser(ghost) {
    const dialog = $("#parentChooserDialog");
    if (!dialog) return;
    state.pendingParentGhost = ghost;
    const isFather = ghost.role === "father";
    const expectedGender = isFather ? "male" : "female";
    const candidates = state.people
        .filter((person) =>
            person.id !== ghost.child.id
            && person.gender === expectedGender
            && !wouldCreateParentCycle(person.id, ghost.child.id)
        )
        .sort((a, b) => fullName(a).localeCompare(fullName(b), "ru"));

    $("#parentChooserEyebrow").textContent = isFather ? "Не указан отец" : "Не указана мать";
    $("#parentChooserTitle").textContent = isFather ? "Выбрать отца" : "Выбрать мать";
    $("#parentChooserCopy").textContent = `Для ${fullName(ghost.child)} можно выбрать существующего человека или создать новую запись.`;
    $("#parentCandidateSelect").innerHTML = candidates.length
        ? `<option value="">Выберите из списка</option>${candidates.map((person) =>
            `<option value="${person.id}">${escapeHtml(fullName(person))} · ${year(person.birth_date) || "?"}</option>`
        ).join("")}`
        : `<option value="">Подходящих людей пока нет</option>`;
    $("#chooseExistingParent").disabled = candidates.length === 0;
    $("#parentChooserError").textContent = "";
    dialog.showModal();
    $("#parentCandidateSelect").focus();
}

function wouldCreateParentCycle(parentId, childId) {
    const queue = [...childrenOf(childId)];
    const visited = new Set();
    while (queue.length) {
        const person = queue.shift();
        if (!person || visited.has(person.id)) continue;
        if (person.id === Number(parentId)) return true;
        visited.add(person.id);
        queue.push(...childrenOf(person.id));
    }
    return false;
}

async function chooseExistingParent() {
    const ghost = state.pendingParentGhost;
    const select = $("#parentCandidateSelect");
    const button = $("#chooseExistingParent");
    const parentId = Number(select.value);
    if (!ghost || !parentId) {
        $("#parentChooserError").textContent = "Выберите человека из списка.";
        return;
    }
    button.disabled = true;
    try {
        await api("/api/relationship", {
            method: "POST",
            body: JSON.stringify({ type: "parent", person1_id: parentId, person2_id: ghost.child.id }),
        });
        if (ghost.siblingGender) {
            location.href = siblingEditorUrl(ghost.child.id, ghost.siblingGender, [parentId]);
        } else {
            location.reload();
        }
    } catch (error) {
        $("#parentChooserError").textContent = error.message;
        button.disabled = false;
    }
}

function setupSiblingChooser() {
    const dialog = $("#siblingChooserDialog");
    if (!dialog) return;
    const close = () => dialog.close();
    $("#closeSiblingChooser").addEventListener("click", close);
    $("#cancelSiblingChooser").addEventListener("click", close);
    $("#continueSibling").addEventListener("click", () => {
        const pending = state.pendingSibling;
        if (!pending) return;
        const parentIds = $("#siblingParentSelect").value.split(",").map(Number).filter(Boolean);
        if (!parentIds.length) return;
        location.href = siblingEditorUrl(pending.person.id, pending.gender, parentIds);
    });
    $("#siblingMissingActions").addEventListener("click", (event) => {
        const button = event.target.closest("button[data-parent-role]");
        const pending = state.pendingSibling;
        if (!button || !pending) return;
        const role = button.dataset.parentRole;
        dialog.close();
        openParentChooser({ role, child: pending.person, siblingGender: pending.gender });
    });
    dialog.addEventListener("close", () => {
        state.pendingSibling = null;
    });
}

function startSiblingCreation(person, gender) {
    const parents = parentsOf(person.id);
    if (parents.length === 1) {
        location.href = siblingEditorUrl(person.id, gender, [parents[0].id]);
        return;
    }
    state.pendingSibling = { person, gender };
    const dialog = $("#siblingChooserDialog");
    const relationName = gender === "female" ? "сестру" : "брата";
    $("#siblingChooserTitle").textContent = `Добавить ${relationName}`;
    const parentField = $("#siblingParentField");
    const missingActions = $("#siblingMissingActions");
    const continueButton = $("#continueSibling");
    if (!parents.length) {
        $("#siblingChooserCopy").textContent = `У ${fullName(person)} родители не указаны. Сначала выберите или создайте хотя бы одного общего родителя.`;
        parentField.hidden = true;
        missingActions.hidden = false;
        continueButton.hidden = true;
    } else {
        $("#siblingChooserCopy").textContent = `Выберите, какие родители будут общими для ${fullName(person)} и новой записи.`;
        parentField.hidden = false;
        missingActions.hidden = true;
        continueButton.hidden = false;
        const bothLabel = parents.map((parent) => shortName(parent)).join(" и ");
        $("#siblingParentSelect").innerHTML = `
            <option value="${parents.map((parent) => parent.id).join(",")}">Оба: ${escapeHtml(bothLabel)}</option>
            ${parents.map((parent) => `<option value="${parent.id}">Только ${escapeHtml(shortName(parent))}</option>`).join("")}
        `;
    }
    dialog.showModal();
}

function siblingEditorUrl(personId, gender, parentIds) {
    const params = new URLSearchParams({
        gender,
        sibling_of: String(personId),
        parent_ids: parentIds.join(","),
    });
    return treePath(`/people/new?${params}`);
}

function setupIdentityEditor(person) {
    const entries = {
        alternate_names: person?.alternate_names || [],
        titles: person?.titles || [],
    };
    const dialog = $("#personIdentityEdit");
    const form = $("#personIdentityForm");
    const submit = $("button[type=submit]", form);
    const remove = $("#deleteIdentityEntry");
    const errorMessage = $("#personIdentityError");
    const closeButtons = $$("[data-close-identity-edit]", dialog);
    let collection;
    let index;
    let aiRevision = 0;

    function render(key) {
        $(identityLists[key].empty).hidden = entries[key].length > 0;
        renderIdentityEntries($(identityLists[key].editor), key, entries[key], true);
    }

    function open(key, entryIndex = null) {
        collection = key;
        index = entryIndex;
        const entry = entries[key][entryIndex];
        const fields = identityLists[key];
        form.reset();
        form.dataset.aiRevision = String(++aiRevision);
        $("#identityAiStatus")?.replaceChildren();
        $("#identityAiSources")?.replaceChildren();
        $("#personIdentityEditHeading").textContent = entry ? fields.edit : fields.add;
        $("#identityNameLabel").textContent = fields.label;
        $("#personNameFields").hidden = $("#personNameFields").disabled = key !== "alternate_names";
        $("#personTitleFields").hidden = $("#personTitleFields").disabled = key !== "titles";
        if (entry) {
            for (const [name, value] of Object.entries(entry)) {
                if (form.elements[name]) form.elements[name].value = value ?? "";
            }
        }
        remove.hidden = !entry;
        errorMessage.hidden = true;
        dialog.showModal();
    }

    async function saveEntry(deleting = false) {
        if (submit.disabled) return;
        const existing = entries[collection][index];
        const fields = identityLists[collection];
        const payload = deleting ? null : Object.fromEntries([...new FormData(form)].map(([key, value]) => [key, value.trim()]));
        submit.disabled = remove.disabled = true;
        closeButtons.forEach((button) => { button.disabled = true; });
        errorMessage.hidden = true;
        try {
            if (payload) {
                if (!payload.name) throw new Error(`Заполните поле «${fields.label}».`);
                if (collection === "titles") validateTitleDates(payload.granted_on, payload.revoked_on);
            }

            let saved = payload;
            if (person && (!existing || existing.id)) {
                const endpoint = `/api/person/${person.id}/${fields.endpoint}${existing ? `/${existing.id}` : ""}`;
                saved = await api(endpoint, deleting
                    ? { method: "DELETE" }
                    : { method: existing ? "PUT" : "POST", body: JSON.stringify(payload) });
            }

            if (deleting) entries[collection].splice(index, 1);
            else if (existing) entries[collection][index] = saved;
            else entries[collection].push(saved);

            dialog.close();
            render(collection);
            $("#personIdentityDraftHint").hidden = Boolean(person)
                && !Object.values(entries).some((items) => items.some((item) => !item.id));
            const editButton = $(`[data-identity-index="${index ?? entries[collection].length - 1}"]`, $(fields.editor));
            (editButton || $(`[data-add-identity="${collection}"]`)).focus();
        } catch (error) {
            errorMessage.textContent = error.message;
            errorMessage.hidden = false;
        } finally {
            submit.disabled = remove.disabled = false;
            closeButtons.forEach((button) => { button.disabled = false; });
        }
    }

    $("#personIdentityDraftHint").hidden = Boolean(person);
    for (const [key, fields] of Object.entries(identityLists)) {
        $(`[data-add-identity="${key}"]`).addEventListener("click", () => open(key));
        $(fields.editor).addEventListener("click", (event) => {
            const button = event.target.closest("[data-identity-index]");
            if (button) open(key, Number(button.dataset.identityIndex));
        });
        render(key);
    }
    closeButtons.forEach((button) => button.addEventListener("click", () => dialog.close()));
    dialog.addEventListener("cancel", (event) => {
        if (submit.disabled) event.preventDefault();
    });
    form.addEventListener("input", () => { errorMessage.hidden = true; });
    form.addEventListener("submit", (event) => {
        event.preventDefault();
        saveEntry();
    });
    remove.addEventListener("click", () => saveEntry(true));
    return {
        entries,
        addSuggestions(key, suggestions) {
            if (!suggestions.length || entries[key].length) return false;
            entries[key].push(...suggestions);
            render(key);
            $("#personIdentityDraftHint").hidden = false;
            return true;
        },
    };
}

function validateTitleDates(granted, revoked) {
    for (const [value, label] of [[granted, "присвоения"], [revoked, "снятия"]]) {
        if (!value) continue;
        const [dateYear, month = 1, day = 1] = value.split("-").map(Number);
        const date = new Date(0);
        date.setUTCFullYear(dateYear, month - 1, day);
        if (dateYear < 1 || date.getUTCFullYear() !== dateYear || date.getUTCMonth() !== month - 1 || date.getUTCDate() !== day) {
            throw new Error(`Некорректно указана дата ${label} титула.`);
        }
    }
    if (partialDateIsAfter(granted, revoked)) {
        throw new Error("Дата снятия титула должна быть не раньше даты присвоения.");
    }
}

function setupEditor() {
    const form = $("#editorForm");
    if (!form) return;
    const match = location.pathname.match(/^\/people\/(\d+)\/edit$/);
    const person = match ? getPerson(Number(match[1])) : null;
    if (match && !person) {
        location.href = treePath("/people");
        return;
    }
    const deleteButton = $("#editorDelete");
    if (person && deleteButton) {
        deleteButton.hidden = false;
        deleteButton.addEventListener("click", () => askDelete(person.id));
    }
    if (person) {
        const exportButton = $("#editorPersonExport");
        exportButton.hidden = false;
        exportButton.dataset.personExport = person.id;
        $("#editorPersonImport").dataset.personImport = person.id;
    }

    const sortedPeople = state.people
        .filter((item) => !person || item.id !== person.id)
        .sort((a, b) => fullName(a).localeCompare(fullName(b), "ru"));
    const optionsFor = (people) => people
        .map((item) => `<option value="${item.id}">${escapeHtml(fullName(item))} · ${year(item.birth_date) || "?"}</option>`)
        .join("");
    const allOptions = optionsFor(sortedPeople);
    form.elements.father_id.innerHTML = `<option value="">Не выбран</option>${optionsFor(sortedPeople.filter((item) => item.gender === "male"))}`;
    form.elements.mother_id.innerHTML = `<option value="">Не выбрана</option>${optionsFor(sortedPeople.filter((item) => item.gender === "female"))}`;
    form.elements.child_ids.innerHTML = allOptions;
    form.elements.spouse_ids.innerHTML = allOptions;
    form._otherParentIds = [];

    if (person) {
        const displayName = [person.first_name, person.patronymic, person.last_name].filter(Boolean).join(" ");
        $("#editorTitle").textContent = displayName;
        $("#editorCrumb").textContent = displayName;
        ["first_name", "patronymic", "last_name", "maiden_name", "gender", "birth_place", "death_place", "burial_place", "occupation", "bio"].forEach((field) => {
            form.elements[field].value = person[field] || "";
        });
        setPartialDateFields(form, "birth", person.birth_date);
        setPartialDateFields(form, "death", person.death_date);
        form.elements.is_deceased.checked = isDeceased(person);
        const accent = form.querySelector(`[name="accent"][value="${person.accent}"]`);
        if (accent) accent.checked = true;
        const currentParents = parentsOf(person.id);
        const father = currentParents.find((item) => item.gender === "male");
        const mother = currentParents.find((item) => item.gender === "female");
        form.elements.father_id.value = father?.id || "";
        form.elements.mother_id.value = mother?.id || "";
        form._otherParentIds = currentParents
            .filter((item) => item.gender !== "male" && item.gender !== "female")
            .map((item) => item.id);
        const childIds = childrenOf(person.id).map((item) => item.id);
        [...form.elements.child_ids.options].forEach((option) => option.selected = childIds.includes(Number(option.value)));
        const spouseIds = spousesOf(person.id).map((item) => item.id);
        [...form.elements.spouse_ids.options].forEach((option) => {
            option.selected = spouseIds.includes(Number(option.value));
        });
        renderPhotoPreview(person, null);
    } else {
        const params = new URLSearchParams(location.search);
        const role = params.get("role");
        const childId = Number(params.get("child")) || 0;
        const siblingOfId = Number(params.get("sibling_of")) || 0;
        const spouseOfId = Number(params.get("spouse_of")) || 0;
        const presetGender = params.get("gender");
        const presetParentIds = (params.get("parent_ids") || "").split(",").map(Number).filter(Boolean);
        $("#editorTitle").textContent = "Новый человек";
        $("#editorCrumb").textContent = "Новая запись";
        $("#editorEyebrow").textContent = "Новая ветвь";
        if (role === "father" || role === "mother") {
            const child = getPerson(childId);
            form.elements.gender.value = role === "father" ? "male" : "female";
            [...form.elements.child_ids.options].forEach((option) => {
                option.selected = Number(option.value) === childId;
            });
            if (child) {
                const roleLabel = role === "father" ? "отца" : "матери";
                $("#editorTitle").textContent = `Добавить ${roleLabel}`;
                $("#editorEyebrow").textContent = `Родитель для ${child.first_name} ${child.last_name}`;
            }
        } else if (spouseOfId) {
            const spouseOf = getPerson(spouseOfId);
            if (spouseOf) {
                if (["male", "female"].includes(presetGender)) form.elements.gender.value = presetGender;
                [...form.elements.spouse_ids.options].forEach((option) => {
                    option.selected = Number(option.value) === spouseOfId;
                });
                $("#editorTitle").textContent = spouseOf.gender === "male" ? "Добавить жену" : (spouseOf.gender === "female" ? "Добавить мужа" : "Добавить супруга");
                $("#editorEyebrow").textContent = `${presetGender === "female" ? "Супруга" : "Супруг"} для ${spouseOf.first_name} ${spouseOf.last_name}`;
            }
        } else if (siblingOfId && ["male", "female"].includes(presetGender)) {
            const siblingOf = getPerson(siblingOfId);
            const presetParents = presetParentIds.map(getPerson).filter(Boolean);
            const father = presetParents.find((parent) => parent.gender === "male");
            const mother = presetParents.find((parent) => parent.gender === "female");
            form.elements.gender.value = presetGender;
            form.elements.father_id.value = father?.id || "";
            form.elements.mother_id.value = mother?.id || "";
            form._otherParentIds = presetParents
                .filter((parent) => parent.gender !== "male" && parent.gender !== "female")
                .map((parent) => parent.id);
            const relationName = presetGender === "female" ? "сестру" : "брата";
            $("#editorTitle").textContent = `Добавить ${relationName}`;
            if (siblingOf) $("#editorEyebrow").textContent = `${presetGender === "female" ? "Сестра" : "Брат"} для ${siblingOf.first_name} ${siblingOf.last_name}`;
        }
        renderPhotoPreview({ first_name: "", last_name: "", accent: "sage" }, null);
    }

    const syncDeathFields = () => {
        const deceased = form.elements.is_deceased.checked;
        ["death_day", "death_month", "death_year", "death_place", "burial_place"].forEach((field) => {
            form.elements[field].disabled = !deceased;
        });
        ["#deathDateField", "#deathPlaceField", "#burialPlaceField"].forEach((selector) => {
            $(selector).classList.toggle("disabled", !deceased);
        });
        if (!deceased) {
            setPartialDateFields(form, "death", "");
            form.elements.death_place.value = "";
            form.elements.burial_place.value = "";
        }
    };
    form.elements.is_deceased.addEventListener("change", syncDeathFields);
    syncDeathFields();

    form.addEventListener("input", () => {
        const previewPerson = {
            first_name: form.elements.first_name.value,
            last_name: form.elements.last_name.value,
            accent: form.elements.accent.value,
            photo_path: person?.photo_path || "",
            photo_original_path: person?.photo_original_path || person?.photo_path || "",
        };
        renderPhotoPreview(previewPerson, state.pendingPhotoCropped);
        updateEditorCompletion(form, person);
    });
    const openPhotoCrop = setupPhotoTools(person, form);
    if ($("#immichGallery")) setupImmichGallery(form, openPhotoCrop);
    const identity = setupIdentityEditor(person);
    if ($(".person-ai-panel").dataset.aiEnabled === "1") setupPersonAi(form, person, identity);
    form.addEventListener("submit", (event) => saveEditor(event, person, identity.entries));
    updateEditorCompletion(form, person);
}

function renderPhotoPreview(person, croppedPhoto = null) {
    const preview = $("#photoPreview");
    if (!preview) return;
    preview.className = `photo-preview accent-${person.accent || "sage"}`;
    let previewUrl = "";
    if (croppedPhoto) {
        previewUrl = URL.createObjectURL(croppedPhoto);
        preview.innerHTML = `<img src="${previewUrl}" alt="Обрезанное превью фотографии">`;
    } else if (person.photo_path) {
        preview.innerHTML = `<img src="${escapeHtml(person.photo_path)}" alt="Обрезанное превью фотографии">`;
    } else {
        preview.innerHTML = `<span>${initials(person) || "ФВ"}</span>`;
    }

    const originalUrl = state.pendingPhotoOriginalUrl || person.photo_original_path || person.photo_path || "";
    preview.classList.toggle("has-full-photo", Boolean(originalUrl));
    preview.tabIndex = originalUrl ? 0 : -1;
    preview.setAttribute("role", originalUrl ? "button" : "img");
    preview.setAttribute("aria-label", originalUrl ? "Открыть полную фотографию" : "Фотография не загружена");
    preview.onclick = originalUrl ? () => openFullPhoto(originalUrl) : null;
    preview.onkeydown = originalUrl ? (event) => {
        if (event.key === "Enter" || event.key === " ") {
            event.preventDefault();
            openFullPhoto(originalUrl);
        }
    } : null;
}

function setupPhotoTools(person, form) {
    const input = $("#photoInput");
    const dialog = $("#photoCropDialog");
    const canvas = $("#photoCropCanvas");
    const zoomInput = $("#photoCropZoom");
    if (!input || !dialog || !canvas || !zoomInput) return;

    const context = canvas.getContext("2d");
    const clampCrop = () => {
        const crop = state.photoCrop;
        if (!crop) return;
        const scale = crop.baseScale * crop.zoom;
        const maxX = Math.max(0, (crop.image.naturalWidth * scale - canvas.width) / 2);
        const maxY = Math.max(0, (crop.image.naturalHeight * scale - canvas.height) / 2);
        crop.offsetX = Math.max(-maxX, Math.min(maxX, crop.offsetX));
        crop.offsetY = Math.max(-maxY, Math.min(maxY, crop.offsetY));
    };
    const drawCrop = () => {
        const crop = state.photoCrop;
        if (!crop) return;
        clampCrop();
        const scale = crop.baseScale * crop.zoom;
        const width = crop.image.naturalWidth * scale;
        const height = crop.image.naturalHeight * scale;
        context.clearRect(0, 0, canvas.width, canvas.height);
        context.drawImage(
            crop.image,
            (canvas.width - width) / 2 + crop.offsetX,
            (canvas.height - height) / 2 + crop.offsetY,
            width,
            height
        );
    };
    const cancelCrop = () => {
        if (state.photoCrop?.sourceUrl) URL.revokeObjectURL(state.photoCrop.sourceUrl);
        input.value = "";
        state.photoCrop = null;
        dialog.close();
    };

    const openPhotoCrop = async (file, beforeOpen) => {
        if (file.size > 5 * 1024 * 1024 || !["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
            throw new Error("Выберите JPG, PNG или WebP размером до 5 МБ.");
        }
        const image = new Image();
        const sourceUrl = URL.createObjectURL(file);
        image.src = sourceUrl;
        try {
            await image.decode();
        } catch {
            URL.revokeObjectURL(sourceUrl);
            throw new Error("Не удалось прочитать фотографию.");
        }
        if (beforeOpen && beforeOpen() === false) {
            URL.revokeObjectURL(sourceUrl);
            return;
        }
        state.photoCrop = {
            file,
            image,
            sourceUrl,
            baseScale: Math.max(canvas.width / image.naturalWidth, canvas.height / image.naturalHeight),
            zoom: 1,
            offsetX: 0,
            offsetY: 0,
            pointerId: null,
            lastX: 0,
            lastY: 0,
        };
        zoomInput.value = "1";
        drawCrop();
        dialog.showModal();
    };
    input.addEventListener("change", async () => {
        const file = input.files[0];
        if (!file) return;
        try {
            await openPhotoCrop(file);
        } catch (error) {
            input.value = "";
            $("#editorError").textContent = error.message;
        }
    });

    zoomInput.addEventListener("input", () => {
        if (!state.photoCrop) return;
        state.photoCrop.zoom = Number(zoomInput.value);
        drawCrop();
    });
    canvas.addEventListener("pointerdown", (event) => {
        const crop = state.photoCrop;
        if (!crop) return;
        crop.pointerId = event.pointerId;
        crop.lastX = event.clientX;
        crop.lastY = event.clientY;
        canvas.setPointerCapture(event.pointerId);
        canvas.classList.add("dragging");
    });
    canvas.addEventListener("pointermove", (event) => {
        const crop = state.photoCrop;
        if (!crop || crop.pointerId !== event.pointerId) return;
        const rect = canvas.getBoundingClientRect();
        crop.offsetX += (event.clientX - crop.lastX) * canvas.width / rect.width;
        crop.offsetY += (event.clientY - crop.lastY) * canvas.height / rect.height;
        crop.lastX = event.clientX;
        crop.lastY = event.clientY;
        drawCrop();
    });
    const endCropDrag = (event) => {
        const crop = state.photoCrop;
        if (!crop || crop.pointerId !== event.pointerId) return;
        crop.pointerId = null;
        canvas.classList.remove("dragging");
    };
    canvas.addEventListener("pointerup", endCropDrag);
    canvas.addEventListener("pointercancel", endCropDrag);
    canvas.addEventListener("wheel", (event) => {
        if (!state.photoCrop) return;
        event.preventDefault();
        state.photoCrop.zoom = Math.max(1, Math.min(3, state.photoCrop.zoom + (event.deltaY > 0 ? -.08 : .08)));
        zoomInput.value = String(state.photoCrop.zoom);
        drawCrop();
    }, { passive: false });

    $("#applyPhotoCrop").addEventListener("click", async () => {
        if (!state.photoCrop) return;
        const crop = state.photoCrop;
        const blob = await canvasBlob(canvas, "image/jpeg", .9);
        const fullBlob = await prepareFullPhoto(crop.image);
        if (!blob || !fullBlob) {
            $("#editorError").textContent = "Не удалось подготовить фотографию.";
            return;
        }
        {
            if (state.pendingPhotoOriginalUrl) URL.revokeObjectURL(state.pendingPhotoOriginalUrl);
            state.pendingPhotoOriginal = fullBlob;
            state.pendingPhotoCropped = blob;
            state.pendingPhotoOriginalUrl = URL.createObjectURL(crop.file);
            URL.revokeObjectURL(crop.sourceUrl);
            state.photoCrop = null;
            dialog.close();
            renderPhotoPreview({
                ...(person || {}),
                first_name: form.elements.first_name.value,
                last_name: form.elements.last_name.value,
                accent: form.elements.accent.value,
            }, blob);
            updateEditorCompletion(form, person);
        }
    });
    $("#cancelPhotoCrop").addEventListener("click", cancelCrop);
    $("#closePhotoCrop").addEventListener("click", cancelCrop);
    dialog.addEventListener("cancel", (event) => {
        event.preventDefault();
        cancelCrop();
    });
    $("#closePhotoLightbox").addEventListener("click", () => $("#photoLightbox").close());
    $("#photoLightbox").addEventListener("click", (event) => {
        if (event.target === $("#photoLightbox")) $("#photoLightbox").close();
    });
    return openPhotoCrop;
}

function canvasBlob(canvas, type, quality) {
    return new Promise((resolve) => canvas.toBlob(resolve, type, quality));
}

async function prepareFullPhoto(image) {
    const maxSide = 3000;
    const ratio = Math.min(1, maxSide / Math.max(image.naturalWidth, image.naturalHeight));
    const canvas = document.createElement("canvas");
    canvas.width = Math.max(1, Math.round(image.naturalWidth * ratio));
    canvas.height = Math.max(1, Math.round(image.naturalHeight * ratio));
    canvas.getContext("2d").drawImage(image, 0, 0, canvas.width, canvas.height);

    let blob = null;
    for (const quality of [.92, .84, .76, .68]) {
        blob = await canvasBlob(canvas, "image/jpeg", quality);
        if (blob && blob.size < 1.8 * 1024 * 1024) break;
    }
    return blob;
}

function openFullPhoto(url) {
    const dialog = $("#photoLightbox");
    const image = $("#fullPhoto");
    if (!dialog || !image || !url) return;
    image.src = url;
    dialog.showModal();
}

function updateEditorCompletion(form, person) {
    const draft = Object.fromEntries(new FormData(form).entries());
    draft.birth_date = composePartialDate(form, "birth");
    draft.photo_path = state.pendingPhotoCropped ? "selected" : (person?.photo_path || "");
    const value = completion(draft);
    $("#editorCompletion").textContent = `${value}%`;
    $("#editorCompletionBar").style.width = `${value}%`;
}

async function saveEditor(event, person, identity) {
    event.preventDefault();
    const form = event.currentTarget;
    const data = Object.fromEntries(new FormData(form).entries());
    delete data.photo;
    for (const [key, items] of Object.entries(identity)) {
        const draft = items.filter((item) => !item.id);
        if (!person || draft.length) data[key] = draft;
    }
    data.is_deceased = form.elements.is_deceased.checked ? 1 : 0;
    data.death_place = form.elements.is_deceased.checked ? form.elements.death_place.value : "";
    data.burial_place = form.elements.is_deceased.checked ? form.elements.burial_place.value : "";
    try {
        data.birth_date = composePartialDate(form, "birth", true);
        data.death_date = form.elements.is_deceased.checked ? composePartialDate(form, "death", true) : "";
    } catch (error) {
        $("#editorError").textContent = error.message;
        return;
    }
    ["birth_day", "birth_month", "birth_year", "death_day", "death_month", "death_year"].forEach((field) => delete data[field]);
    data.parent_ids = [...new Set([
        Number(form.elements.father_id.value) || 0,
        Number(form.elements.mother_id.value) || 0,
        ...(form._otherParentIds || []),
    ].filter(Boolean))];
    data.child_ids = [...form.elements.child_ids.selectedOptions].map((option) => Number(option.value));
    data.spouse_ids = [...form.elements.spouse_ids.selectedOptions].map((option) => Number(option.value));
    const overlap = data.parent_ids.filter((id) => data.child_ids.includes(id));
    if (overlap.length) {
        $("#editorError").textContent = "Один человек не может одновременно быть родителем и ребёнком.";
        return;
    }
    if (data.spouse_ids.some((id) => data.parent_ids.includes(id) || data.child_ids.includes(id))) {
        $("#editorError").textContent = "Супруг не может одновременно быть указан родителем или ребёнком.";
        return;
    }
    try {
        const saved = await api(person ? `/api/person/${person.id}` : "/api/person", {
            method: person ? "PUT" : "POST",
            body: JSON.stringify(data),
        });
        if (state.pendingPhotoOriginal && state.pendingPhotoCropped) {
            const photoData = new FormData();
            photoData.append("photo_original", state.pendingPhotoOriginal, "original.jpg");
            photoData.append("photo_cropped", state.pendingPhotoCropped, "preview.jpg");
            await api(`/api/person/${saved.id}/photo`, { method: "POST", body: photoData });
        }
        const params = new URLSearchParams(location.search);
        if (!person && params.get("then") === "sibling") {
            const siblingOfId = Number(params.get("sibling_of")) || 0;
            const siblingGender = params.get("sibling_gender");
            if (siblingOfId && ["male", "female"].includes(siblingGender)) {
                location.href = siblingEditorUrl(siblingOfId, siblingGender, [saved.id]);
                return;
            }
        }
        location.href = treePath("/people?saved=1");
    } catch (error) {
        $("#editorError").textContent = error.message;
    }
}

function setupTree() {
    const viewport = $("#treeViewport");
    const stage = $("#treeStage");
    const rows = $("#treeRows");
    const canvas = $("#connectors");
    if (!viewport || !stage || !rows || !canvas) return;

    const hashParams = new URLSearchParams(location.hash.replace(/^#/, ""));
    const requestedRootId = Number(hashParams.get("from"));
    state.treeRootId = getPerson(requestedRootId) ? requestedRootId : null;
    state.treeSurnameFilter = sessionStorage.getItem("temporaryTreeSurname") || "";
    sessionStorage.removeItem("temporaryTreeSurname");
    const focusedPeople = state.treeRootId
        ? ancestorLineOf(state.treeRootId)
        : surnameLinePeople(state.treeSurnameFilter);
    const visibleIds = new Set(focusedPeople.map((person) => person.id));
    state.treeViewMode = ["compact", "unions", "free"].includes(state.currentAccount?.tree_view_mode)
        ? state.currentAccount.tree_view_mode : "compact";
    state.showGhostCards = Number(state.currentAccount?.show_ghost_cards) === 1;
    state.treeLineStyle = ["orthogonal", "straight"].includes(state.currentAccount?.tree_line_style)
        ? state.currentAccount.tree_line_style : "orthogonal";
    const viewModeSelect = $("#treeViewMode");
    viewModeSelect.value = state.treeViewMode;
    const ghostModeSelect = $("#treeGhostMode");
    ghostModeSelect.value = state.showGhostCards ? "show" : "hide";
    const lineStyleSelect = $("#treeLineStyle");
    lineStyleSelect.value = state.treeLineStyle;
    const surnameFilterSelect = $("#treeSurnameFilter");
    [...new Set(state.people
        .filter((person) => person.gender === "male" && String(person.last_name || "").trim())
        .map((person) => String(person.last_name).trim()))]
        .sort((left, right) => left.localeCompare(right, "ru"))
        .forEach((surname) => surnameFilterSelect.add(new Option(surname, surname)));
    surnameFilterSelect.value = state.treeSurnameFilter;
    const settingsDialog = $("#treeSettingsDialog");
    const settingsForm = $("#treeSettingsForm");
    const settingsError = $("#treeSettingsError");
    const closeSettings = () => settingsDialog.close();
    $("#treeSettingsButton").addEventListener("click", () => {
        viewModeSelect.value = state.treeViewMode;
        ghostModeSelect.value = state.showGhostCards ? "show" : "hide";
        lineStyleSelect.value = state.treeLineStyle;
        surnameFilterSelect.value = state.treeSurnameFilter;
        settingsError.textContent = "";
        settingsDialog.showModal();
    });
    $("#closeTreeSettings").addEventListener("click", closeSettings);
    $("#cancelTreeSettings").addEventListener("click", closeSettings);
    settingsDialog.addEventListener("click", (event) => {
        if (event.target === settingsDialog) closeSettings();
    });
    settingsForm.addEventListener("submit", async (event) => {
        event.preventDefault();
        const submitButton = settingsForm.querySelector('[type="submit"]');
        submitButton.disabled = true;
        settingsError.textContent = "";
        try {
            await api("/api/tree-preferences", {
                method: "PUT",
                body: JSON.stringify({
                    tree_view_mode: viewModeSelect.value,
                    show_ghost_cards: ghostModeSelect.value === "show",
                    tree_line_style: lineStyleSelect.value,
                }),
            });
            const selectedSurname = surnameFilterSelect.value.trim();
            if (selectedSurname) sessionStorage.setItem("temporaryTreeSurname", selectedSurname);
            else sessionStorage.removeItem("temporaryTreeSurname");
            if (selectedSurname && location.hash) {
                history.replaceState(null, "", location.pathname + location.search);
            }
            location.reload();
        } catch (error) {
            submitButton.disabled = false;
            settingsError.textContent = error.message;
        }
    });
    const mainBranchIds = lineageIds(Number(state.archiveSettings.main_branch_person_id));
    const primaryUnionByPerson = primaryUnionMap(focusedPeople);
    const rendered = new Set();
    const orderRank = new Map();
    const actualGenerations = computeGenerations(focusedPeople);
    const labels = ["Неизвестные предки", "Первое поколение", "Второе поколение", "Третье поколение", "Четвёртое поколение"];

    if (state.treeViewMode === "free") {
        renderFreeCards();
    } else for (let level = 0; level <= actualGenerations.length; level += 1) {
        const generation = level === 0 ? [] : (actualGenerations[level - 1] || []);
        const ghostFamilies = (actualGenerations[level] || [])
            .map((child) => ({ child, ghosts: missingParentGhosts(child) }))
            .filter((family) => family.ghosts.length);
        if (!generation.length && !ghostFamilies.length) continue;

        const row = document.createElement("div");
        row.className = "generation";
        row.dataset.level = String(level);
        row.innerHTML = `<span class="generation-label">${labels[level] || `${level}-е поколение`}</span>`;
        const generationIds = new Set(generation.map((person) => person.id));
        const groupedIds = new Set(rendered);
        const familyGroups = [];

        if (state.treeViewMode === "unions") {
            const unionPairs = new Map();
            state.relationships
                .filter((relation) => relation.type === "spouse"
                    && generationIds.has(relation.person1_id) && generationIds.has(relation.person2_id))
                .forEach((relation) => {
                    const first = getPerson(relation.person1_id);
                    const second = getPerson(relation.person2_id);
                    if (first && second) unionPairs.set(unionKeyFor([first.id, second.id]), [first, second]);
                });
            (actualGenerations[level] || []).forEach((child) => {
                const parents = parentsOf(child.id).filter((parent) => generationIds.has(parent.id));
                if (parents.length < 2) return;
                const pair = parents.slice(0, 2);
                unionPairs.set(unionKeyFor(pair.map((parent) => parent.id)), pair);
            });
            unionPairs.forEach((pair) => familyGroups.push(pair));
            const unionMemberIds = new Set(familyGroups.flatMap((group) => group.map((member) => member.id)));
            generation
                .filter((person) => !unionMemberIds.has(person.id))
                .forEach((person) => familyGroups.push([person]));
        } else {
            generation
                .sort((a, b) => (a.birth_date || "").localeCompare(b.birth_date || ""))
                .forEach((person) => {
                    if (groupedIds.has(person.id)) return;
                    const group = orderSpouseComponent(
                        spouseComponent(person, generationIds, groupedIds),
                        orderRank
                    );
                    group.forEach((member) => groupedIds.add(member.id));
                    familyGroups.push(group);
                });
        }

        familyGroups.sort((left, right) => {
            const parentRank = (group) => {
                const ranks = group
                    .flatMap((member) => parentsOf(member.id))
                    .map((parent) => orderRank.get(parent.id))
                    .filter((rank) => Number.isFinite(rank));
                if (ranks.length) return ranks.reduce((sum, rank) => sum + rank, 0) / ranks.length;
                const earliestYear = Math.min(...group.map((member) => Number(year(member.birth_date)) || 9999));
                return 10000 + earliestYear;
            };
            return parentRank(left) - parentRank(right);
        });

        const currentRank = new Map();
        familyGroups.forEach((group, index) => group.forEach((member) => {
            if (!currentRank.has(member.id)) currentRank.set(member.id, index);
        }));
        const branchKeyForGroup = (group) => {
            const parentIds = [...new Set(group.flatMap((member) => parentsOf(member.id).map((parent) => parent.id)))].sort((a, b) => a - b);
            return parentIds.length
                ? `parents:${parentIds.join(":")}`
                : `roots:${group.map((member) => member.id).sort((a, b) => a - b).join(":")}`;
        };
        const rowEntries = familyGroups.map((group, index) => ({
            type: "people",
            group,
            rank: index,
            branchKey: branchKeyForGroup(group),
            unionKey: state.treeViewMode === "unions" ? unionKeyFor(group.map((member) => member.id)) : "",
        }));
        ghostFamilies.forEach((family) => {
            const knownRanks = parentsOf(family.child.id)
                .map((parent) => currentRank.get(parent.id))
                .filter((rank) => Number.isFinite(rank));
            const rank = knownRanks.length
                ? knownRanks.reduce((sum, value) => sum + value, 0) / knownRanks.length + .2
                : 10000 + (Number(year(family.child.birth_date)) || 9999);
            const knownBranch = knownRanks.length ? rowEntries[knownRanks[0]]?.branchKey : null;
            rowEntries.push({
                type: "ghosts",
                ...family,
                rank,
                branchKey: knownBranch || `missing:${family.child.id}`,
            });
        });
        rowEntries.sort((left, right) => left.rank - right.rank);

        let previousBranchKey = null;
        rowEntries.forEach((entry, groupIndex) => {
            const unit = document.createElement("div");
            unit.className = `family-unit${entry.type === "ghosts" ? " ghost-unit" : ""}`;
            if (groupIndex > 0 && entry.branchKey !== previousBranchKey) {
                unit.classList.add("branch-start");
            }
            unit.dataset.branch = entry.branchKey;
            if (entry.type === "people") {
                unit.dataset.personIds = entry.group.map((member) => member.id).join(",");
                if (entry.unionKey) unit.dataset.unionKey = entry.unionKey;
            } else {
                unit.dataset.ghostChild = String(entry.child.id);
            }
            previousBranchKey = entry.branchKey;
            const members = entry.type === "people" ? entry.group : entry.ghosts;
            members.forEach((member, index) => {
                if (index > 0) {
                    const marriage = document.createElement("span");
                    const previousMember = members[index - 1];
                    const married = entry.type === "ghosts" || areSpouses(previousMember.id, member.id);
                    const coParents = entry.type === "people" && shareAChild(previousMember.id, member.id);
                    marriage.className = married ? "marriage-link" : (coParents ? "co-parent-link" : "family-spacer");
                    if (married) {
                        marriage.title = "Семейный союз";
                        marriage.textContent = "♡";
                        if (entry.type === "people") {
                            marriage.dataset.spouseIds = `${previousMember.id},${member.id}`;
                        }
                    } else if (coParents) {
                        marriage.title = "Родители общих детей";
                        marriage.textContent = "•";
                    }
                    unit.append(marriage);
                }
                if (entry.type === "people") {
                    const isPrimaryOccurrence = state.treeViewMode !== "unions"
                        || primaryUnionByPerson.get(member.id) === entry.unionKey;
                    const card = createTreeCard(member, {
                        cardKey: entry.unionKey ? `${entry.unionKey}:${member.id}` : `person:${member.id}`,
                        primary: isPrimaryOccurrence,
                        duplicate: state.treeViewMode === "unions" && !isPrimaryOccurrence,
                        mainBranch: mainBranchIds.has(member.id),
                    });
                    if (member.id === state.treeRootId) card.classList.add("central-person");
                    unit.append(card);
                    rendered.add(member.id);
                    orderRank.set(member.id, groupIndex);
                } else {
                    unit.append(createGhostCard(member));
                }
            });
            row.append(unit);
        });
        rows.append(row);
    }
    if (state.treeViewMode === "free") layoutFreeTree();
    else layoutTreeRows();
    const rootPerson = getPerson(state.treeRootId);
    $("#personCount").textContent = rootPerson
        ? `Предки: ${fullName(rootPerson)}`
        : `${focusedPeople.length} ${plural(focusedPeople.length, ["человек", "человека", "человек"])}`;
    $(".tree-toolbar .muted").textContent = rootPerson
        ? "прямая линия родства"
        : (state.treeSurnameFilter ? `в фамильной ветви «${state.treeSurnameFilter}»` : "в семейном архиве");
    const mainBranchPerson = getPerson(state.archiveSettings.main_branch_person_id);
    const familyHeadPerson = getPerson(state.archiveSettings.family_head_person_id);
    const mainBranchSummary = $("#treeMainBranch");
    const familyHeadSummary = $("#treeFamilyHead");
    mainBranchSummary.hidden = !mainBranchPerson;
    mainBranchSummary.textContent = mainBranchPerson ? `Главная ветвь: ${shortName(mainBranchPerson)}` : "";
    familyHeadSummary.hidden = !familyHeadPerson;
    familyHeadSummary.textContent = familyHeadPerson ? `Глава: ${shortName(familyHeadPerson)}` : "";
    const resetFocusedTree = $("#resetFocusedTree");
    resetFocusedTree.hidden = !rootPerson && !state.treeSurnameFilter;
    resetFocusedTree.addEventListener("click", () => {
        history.replaceState(null, "", location.pathname + location.search);
        location.reload();
    });
    setupTreeContextMenu(rows);
    if (state.treeViewMode === "free") setupFreeLayoutEditing();
    const setHoveredPerson = (personId) => {
        state.hoveredTreePersonId = personId || null;
        $$(".marriage-link[data-spouse-ids]", rows).forEach((link) => {
            const spouseIds = link.dataset.spouseIds.split(",").map(Number);
            link.classList.toggle("relative-highlight", spouseIds.includes(Number(personId)));
        });
        requestAnimationFrame(drawConnectors);
    };
    rows.addEventListener("pointerover", (event) => {
        const card = event.target.closest(".person-card[data-person-id]");
        if (!card || card.contains(event.relatedTarget)) return;
        setHoveredPerson(Number(card.dataset.personId));
    });
    rows.addEventListener("pointerout", (event) => {
        const card = event.target.closest(".person-card[data-person-id]");
        if (!card || card.contains(event.relatedTarget)) return;
        setHoveredPerson(null);
    });
    rows.addEventListener("focusin", (event) => {
        const card = event.target.closest(".person-card[data-person-id]");
        if (card) setHoveredPerson(Number(card.dataset.personId));
    });
    rows.addEventListener("focusout", (event) => {
        if (!event.relatedTarget?.closest?.(".person-card[data-person-id]")) setHoveredPerson(null);
    });
    $("#loading").classList.add("hidden");

    function renderFreeCards() {
        rows.classList.add("free-layout");
        if (!canEditArchive()) rows.classList.add("free-readonly");
        const row = document.createElement("div");
        row.className = "generation free-generation";
        focusedPeople.forEach((person) => {
            const unit = document.createElement("div");
            unit.className = "family-unit free-unit";
            unit.dataset.personIds = String(person.id);
            const card = createTreeCard(person, {
                cardKey: `free:${person.id}`,
                primary: true,
                mainBranch: mainBranchIds.has(person.id),
            });
            if (person.id === state.treeRootId) card.classList.add("central-person");
            unit.append(card);
            row.append(unit);
        });
        rows.append(row);
    }

    function layoutFreeTree() {
        const row = $(".free-generation", rows);
        const units = $$(".free-unit", row);
        const unitByPerson = new Map(units.map((unit) => [Number(unit.dataset.personIds), unit]));
        const placed = new Map();
        const occupied = [];
        const fits = (x, y, width, height) => !occupied.some((box) =>
            x < box.x + box.width + 42 && x + width + 42 > box.x
            && y < box.y + box.height + 54 && y + height + 54 > box.y
        );
        const occupy = (id, unit, x, y) => {
            const position = { x: Math.max(40, x), y: Math.max(40, y) };
            unit.style.left = `${position.x}px`;
            unit.style.top = `${position.y}px`;
            placed.set(id, position);
            occupied.push({ ...position, width: unit.offsetWidth, height: unit.offsetHeight });
        };
        units.forEach((unit) => {
            const id = Number(unit.dataset.personIds);
            const saved = state.freePositions.get(id);
            if (saved) occupy(id, unit, saved.x, saved.y);
        });
        const relativesOf = (id) => [...new Set([
            ...parentsOf(id), ...childrenOf(id), ...spousesOf(id),
        ].map((person) => person.id))];
        const offsets = [[260, 0], [-260, 0], [0, 300], [0, -300], [260, 300], [-260, 300], [520, 0], [-520, 0]];
        let pending = units.filter((unit) => !placed.has(Number(unit.dataset.personIds)));
        let changed = true;
        while (pending.length && changed) {
            changed = false;
            pending = pending.filter((unit) => {
                const id = Number(unit.dataset.personIds);
                const relativePosition = relativesOf(id).map((relativeId) => placed.get(relativeId)).find(Boolean);
                if (!relativePosition) return true;
                const offset = offsets.find(([dx, dy]) => fits(relativePosition.x + dx, relativePosition.y + dy, unit.offsetWidth, unit.offsetHeight));
                const [dx, dy] = offset || [260, 300];
                occupy(id, unit, relativePosition.x + dx, relativePosition.y + dy);
                changed = true;
                return false;
            });
        }
        pending.forEach((unit, index) => {
            const width = unit.offsetWidth;
            const height = unit.offsetHeight;
            let x = 60 + (index % 5) * 260;
            let y = 60 + Math.floor(index / 5) * 300;
            while (!fits(x, y, width, height)) x += 260;
            occupy(Number(unit.dataset.personIds), unit, x, y);
        });
        const maxX = Math.max(viewport.clientWidth, ...occupied.map((box) => box.x + box.width + 120));
        const maxY = Math.max(viewport.clientHeight, ...occupied.map((box) => box.y + box.height + 120));
        row.style.width = `${maxX}px`;
        row.style.height = `${maxY}px`;
    }

    function setupFreeLayoutEditing() {
        if (!canEditArchive()) return;
        const editButton = $("#freeLayoutEdit");
        if (!editButton) return;
        editButton.hidden = false;
        const selectedIds = new Set();
        const syncSelection = () => {
            $$(".free-unit", rows).forEach((unit) => {
                const selected = selectedIds.has(Number(unit.dataset.personIds));
                unit.classList.toggle("selected", selected);
                const card = $(".person-card", unit);
                if (card) card.setAttribute("aria-selected", selected ? "true" : "false");
            });
        };
        const clearSelection = () => {
            selectedIds.clear();
            syncSelection();
        };
        const beginEditing = () => {
            state.freeLayoutEditing = true;
            rows.classList.add("free-editing");
            editButton.textContent = "Сохранить";
            editButton.setAttribute("aria-pressed", "true");
            editButton.title = "Сохранить общую раскладку";
        };
        const saveLayout = async () => {
            const positions = $$(".free-unit", rows).map((unit) => ({
                person_id: Number(unit.dataset.personIds),
                x: parseFloat(unit.style.left) || 0,
                y: parseFloat(unit.style.top) || 0,
            }));
            editButton.disabled = true;
            editButton.textContent = "Сохраняем…";
            try {
                const result = await api("/api/tree-positions", {
                    method: "PUT",
                    body: JSON.stringify({ positions }),
                });
                (result.positions || positions).forEach((position) => {
                    state.freePositions.set(Number(position.person_id), {
                        x: Number(position.x), y: Number(position.y),
                    });
                });
                state.freeLayoutEditing = false;
                rows.classList.remove("free-editing");
                clearSelection();
                editButton.textContent = "Редактировать";
                editButton.setAttribute("aria-pressed", "false");
                editButton.title = "Изменить общую раскладку";
                notify("Расположение карточек сохранено");
            } catch (error) {
                editButton.textContent = "Сохранить";
                notify(error.message, true);
            } finally {
                editButton.disabled = false;
            }
        };
        editButton.addEventListener("click", () => {
            if (state.freeLayoutEditing) saveLayout();
            else beginEditing();
        });

        let drag = null;
        let marquee = null;
        const selectionBox = document.createElement("div");
        selectionBox.className = "tree-selection-box";
        selectionBox.hidden = true;
        rows.append(selectionBox);
        const rowPoint = (event) => {
            const rect = rows.getBoundingClientRect();
            return {
                x: (event.clientX - rect.left) / state.scale,
                y: (event.clientY - rect.top) / state.scale,
            };
        };
        rows.addEventListener("pointerdown", (event) => {
            if (!state.freeLayoutEditing) return;
            const card = event.target.closest(".person-card[data-person-id]");
            if (event.button !== 0) return;
            if (!card) {
                if (event.pointerType === "touch") return;
                event.preventDefault();
                event.stopPropagation();
                const additive = event.ctrlKey || event.metaKey;
                const start = rowPoint(event);
                marquee = {
                    pointerId: event.pointerId,
                    start,
                    startClientX: event.clientX,
                    startClientY: event.clientY,
                    baseIds: additive ? new Set(selectedIds) : new Set(),
                };
                if (!additive) clearSelection();
                selectionBox.hidden = false;
                selectionBox.style.left = `${start.x}px`;
                selectionBox.style.top = `${start.y}px`;
                selectionBox.style.width = "0px";
                selectionBox.style.height = "0px";
                rows.setPointerCapture(event.pointerId);
                return;
            }
            const unit = card.closest(".free-unit");
            event.preventDefault();
            event.stopPropagation();
            const personId = Number(card.dataset.personId);
            const wasSelected = selectedIds.has(personId);
            const additive = event.ctrlKey || event.metaKey;
            if (!wasSelected) {
                if (!additive) selectedIds.clear();
                selectedIds.add(personId);
            }
            syncSelection();
            const origins = [...selectedIds].map((id) => {
                const selectedUnit = rows.querySelector(`.free-unit[data-person-ids="${id}"]`);
                return selectedUnit ? {
                    id,
                    unit: selectedUnit,
                    x: parseFloat(selectedUnit.style.left) || 0,
                    y: parseFloat(selectedUnit.style.top) || 0,
                } : null;
            }).filter(Boolean);
            drag = {
                card, unit, personId, wasSelected, additive, origins,
                startX: event.clientX, startY: event.clientY,
                moved: false,
            };
            card.setPointerCapture(event.pointerId);
            card.classList.add("moving");
        });
        rows.addEventListener("pointermove", (event) => {
            if (marquee && event.pointerId === marquee.pointerId) {
                const current = rowPoint(event);
                const left = Math.min(marquee.start.x, current.x);
                const top = Math.min(marquee.start.y, current.y);
                const width = Math.abs(current.x - marquee.start.x);
                const height = Math.abs(current.y - marquee.start.y);
                selectionBox.style.left = `${left}px`;
                selectionBox.style.top = `${top}px`;
                selectionBox.style.width = `${width}px`;
                selectionBox.style.height = `${height}px`;
                const clientBox = {
                    left: Math.min(marquee.startClientX, event.clientX),
                    right: Math.max(marquee.startClientX, event.clientX),
                    top: Math.min(marquee.startClientY, event.clientY),
                    bottom: Math.max(marquee.startClientY, event.clientY),
                };
                selectedIds.clear();
                marquee.baseIds.forEach((id) => selectedIds.add(id));
                $$(".free-unit", rows).forEach((unit) => {
                    const rect = unit.getBoundingClientRect();
                    if (rect.left < clientBox.right && rect.right > clientBox.left
                        && rect.top < clientBox.bottom && rect.bottom > clientBox.top) {
                        selectedIds.add(Number(unit.dataset.personIds));
                    }
                });
                syncSelection();
                return;
            }
            if (!drag) return;
            const dx = (event.clientX - drag.startX) / state.scale;
            const dy = (event.clientY - drag.startY) / state.scale;
            if (!drag.moved && Math.abs(dx) + Math.abs(dy) <= 4) return;
            drag.moved = true;
            const leftmost = Math.min(...drag.origins.map((origin) => origin.x + dx));
            const topmost = Math.min(...drag.origins.map((origin) => origin.y + dy));
            const shiftX = leftmost < 40 ? 40 - leftmost : 0;
            const shiftY = topmost < 40 ? 40 - topmost : 0;
            if (shiftX || shiftY) {
                $$(".free-unit", rows).forEach((unit) => {
                    unit.style.left = `${(parseFloat(unit.style.left) || 0) + shiftX}px`;
                    unit.style.top = `${(parseFloat(unit.style.top) || 0) + shiftY}px`;
                });
                drag.origins.forEach((origin) => {
                    origin.x += shiftX;
                    origin.y += shiftY;
                });
                state.x -= shiftX * state.scale;
                state.y -= shiftY * state.scale;
                applyTransform();
            }
            drag.origins.forEach((origin) => {
                origin.unit.style.left = `${origin.x + dx}px`;
                origin.unit.style.top = `${origin.y + dy}px`;
            });
            sizeStage();
            requestAnimationFrame(drawConnectors);
        });
        const finish = (event) => {
            if (marquee && event.pointerId === marquee.pointerId) {
                marquee = null;
                selectionBox.hidden = true;
                return;
            }
            if (!drag) return;
            const current = drag;
            drag = null;
            current.card.classList.remove("moving");
            if (!current.moved) {
                if (current.additive && current.wasSelected) {
                    selectedIds.delete(current.personId);
                } else if (!current.additive) {
                    selectedIds.clear();
                    selectedIds.add(current.personId);
                }
                syncSelection();
            }
        };
        rows.addEventListener("pointerup", finish);
        rows.addEventListener("pointercancel", finish);
    }

    function sizeStage() {
        const width = Math.max(rows.scrollWidth, viewport.clientWidth);
        const height = Math.max(rows.scrollHeight, viewport.clientHeight);
        stage.style.width = `${width}px`;
        stage.style.height = `${height}px`;
        canvas.width = width * devicePixelRatio;
        canvas.height = height * devicePixelRatio;
        canvas.style.width = `${width}px`;
        canvas.style.height = `${height}px`;
    }

    function layoutTreeRows() {
        const generationRows = $$(".generation", rows);
        const personPlacement = new Map();
        const ancestryMemo = new Map();
        const ancestryLoad = (personId, trail = new Set()) => {
            if (ancestryMemo.has(personId)) return ancestryMemo.get(personId);
            if (trail.has(personId)) return 0;
            const nextTrail = new Set(trail);
            nextTrail.add(personId);
            const parents = parentsOf(personId).filter((parent) => visibleIds.has(parent.id));
            const load = parents.reduce((sum, parent) => sum + 1 + ancestryLoad(parent.id, nextTrail), 0);
            const limited = Math.min(8, load);
            ancestryMemo.set(personId, limited);
            return limited;
        };
        const rowNodes = generationRows.map((row, rowIndex) => {
            const nodes = $$(".family-unit", row).map((element, nodeIndex) => {
                const personIds = (element.dataset.personIds || "").split(",").filter(Boolean).map(Number);
                const node = {
                    id: `${rowIndex}:${nodeIndex}`,
                    element,
                    personIds,
                    ghostChildId: Number(element.dataset.ghostChild) || 0,
                    width: element.offsetWidth,
                    height: element.offsetHeight,
                    branchKey: element.dataset.branch || "",
                    unionKey: element.dataset.unionKey || "",
                    personCenters: new Map(),
                    x: 0,
                    center: 0,
                    ancestryLoad: 0,
                };
                personIds.forEach((id) => {
                    const card = element.querySelector(`[data-person-id="${id}"]`);
                    const localCenter = card ? card.offsetLeft + card.offsetWidth / 2 : node.width / 2;
                    node.personCenters.set(id, localCenter);
                    if (card?.dataset.primaryOccurrence !== "false" || !personPlacement.has(id)) {
                        personPlacement.set(id, { node, localCenter });
                    }
                    node.ancestryLoad = Math.max(node.ancestryLoad, ancestryLoad(id));
                });
                return node;
            });
            return { row, nodes };
        });

        let widestRow = 0;
        for (let rowIndex = rowNodes.length - 1; rowIndex >= 0; rowIndex -= 1) {
            const { row, nodes } = rowNodes[rowIndex];
            const childrenForNode = (node) => {
                if (node.ghostChildId) return [getPerson(node.ghostChildId)].filter(Boolean);
                if (state.treeViewMode === "unions" && node.personIds.length === 2) {
                    const [firstId, secondId] = node.personIds;
                    return childrenOf(firstId).filter((child) =>
                        visibleIds.has(child.id)
                        && parentsOf(child.id).some((parent) => parent.id === secondId)
                    );
                }
                return node.personIds.flatMap((id) => childrenOf(id))
                    .filter((child) => visibleIds.has(child.id));
            };
            const childPlacementsFor = (node) => {
                const children = childrenForNode(node);
                return [...new Map(children.map((child) => [child.id, personPlacement.get(child.id)]).filter(([, placement]) => placement)).values()];
            };
            const preferredNodeLeft = (node) => {
                if (node.ghostChildId) {
                    const childPlacement = personPlacement.get(node.ghostChildId);
                    return childPlacement
                        ? childPlacement.node.x + childPlacement.localCenter - node.width / 2
                        : null;
                }
                if (state.treeViewMode === "unions") {
                    const children = childrenForNode(node);
                    const sourceCenters = node.personIds
                        .map((id) => node.personCenters.get(id))
                        .filter((center) => Number.isFinite(center));
                    const sourceCenter = sourceCenters.length
                        ? sourceCenters.reduce((sum, center) => sum + center, 0) / sourceCenters.length
                        : node.width / 2;
                    const targets = children
                        .map((child) => personPlacement.get(child.id))
                        .filter(Boolean)
                        .map((placement) => placement.node.x + placement.localCenter - sourceCenter);
                    return targets.length
                        ? targets.reduce((sum, target) => sum + target, 0) / targets.length
                        : null;
                }
                const targets = [];
                node.personIds.forEach((parentId) => {
                    const parentCenter = node.personCenters.get(parentId);
                    if (!Number.isFinite(parentCenter)) return;
                    childrenOf(parentId)
                        .filter((child) => visibleIds.has(child.id))
                        .forEach((child) => {
                            const childPlacement = personPlacement.get(child.id);
                            if (!childPlacement) return;
                            targets.push(
                                childPlacement.node.x + childPlacement.localCenter - parentCenter
                            );
                        });
                });
                return targets.length
                    ? targets.reduce((sum, target) => sum + target, 0) / targets.length
                    : null;
            };

            const clustersByChildren = new Map();
            nodes.forEach((node, originalIndex) => {
                const childPlacements = childPlacementsFor(node);
                const signature = childPlacements.length
                    ? childPlacements.map((placement) => placement.node.id).sort().join("|")
                    : `leaf:${originalIndex}`;
                if (!clustersByChildren.has(signature)) {
                    clustersByChildren.set(signature, { nodes: [], originalIndex });
                }
                clustersByChildren.get(signature).nodes.push(node);
            });

            const clusters = [...clustersByChildren.values()].map((cluster) => {
                const internalGap = 12;
                let innerCursor = 0;
                const preferredClusterLefts = [];
                cluster.nodes.forEach((node) => {
                    const preferredLeft = preferredNodeLeft(node);
                    if (preferredLeft !== null) preferredClusterLefts.push(preferredLeft - innerCursor);
                    innerCursor += node.width + internalGap;
                });
                const width = Math.max(0, innerCursor - internalGap);
                const preferredLeft = preferredClusterLefts.length
                    ? preferredClusterLefts.reduce((sum, value) => sum + value, 0) / preferredClusterLefts.length
                    : null;
                const ancestryLoad = Math.max(0, ...cluster.nodes.map((node) => node.ancestryLoad));
                return { ...cluster, width, internalGap, preferredLeft, ancestryLoad };
            }).sort((left, right) => {
                if (left.preferredLeft === null && right.preferredLeft === null) return left.originalIndex - right.originalIndex;
                if (left.preferredLeft === null) return 1;
                if (right.preferredLeft === null) return -1;
                return left.preferredLeft - right.preferredLeft;
            });

            let cursor = 0;
            let previousBranch = null;
            let previousCluster = null;
            clusters.forEach((cluster, clusterIndex) => {
                const branchKey = cluster.nodes[0]?.branchKey || "";
                const sameBranch = clusterIndex > 0 && branchKey === previousBranch;
                const ancestryReserve = Math.min(
                    180,
                    ((previousCluster?.ancestryLoad || 0) + cluster.ancestryLoad) * 18
                );
                const gap = clusterIndex === 0 ? 0 : (sameBranch ? 54 : 190 + ancestryReserve);
                const preferredLeft = cluster.preferredLeft === null
                    ? cursor + gap
                    : cluster.preferredLeft;
                let clusterX = Math.max(cursor + gap, preferredLeft);

                cluster.nodes.forEach((node) => {
                    node.x = clusterX;
                    node.center = node.x + node.width / 2;
                    clusterX += node.width + cluster.internalGap;
                });
                cursor = clusterX - cluster.internalGap;
                previousBranch = branchKey;
                previousCluster = cluster;
            });

            const rowWidth = Math.max(cursor, ...nodes.map((node) => node.x + node.width), 0);
            widestRow = Math.max(widestRow, rowWidth);
            row.style.width = `${rowWidth}px`;
            row.style.height = `${Math.max(...nodes.map((node) => node.height), 1)}px`;
            row.classList.add("laid-out");
            nodes.forEach((node) => {
                node.element.style.left = `${node.x}px`;
                node.element.style.top = "0";
            });
        }

        rowNodes.forEach(({ row }) => {
            row.style.width = `${widestRow}px`;
        });
    }

    function drawConnectors() {
        const context = canvas.getContext("2d");
        context.setTransform(devicePixelRatio, 0, 0, devicePixelRatio, 0, 0);
        context.clearRect(0, 0, canvas.width, canvas.height);
        context.strokeStyle = "#9f9689";
        context.lineWidth = 1;
        context.lineJoin = "miter";
        context.lineCap = "square";
        const stageRect = stage.getBoundingClientRect();
        const unscaled = (value) => value / state.scale;
        if (state.treeViewMode === "free") {
            drawFreeConnectors(context, stageRect, unscaled);
            return;
        }

        const families = new Map();
        focusedPeople.forEach((child) => {
            const parentRefs = [
                ...parentsOf(child.id).map((parent) => `person:${parent.id}`),
                ...missingParentGhosts(child).map((ghost) => `ghost:${ghost.role}:${child.id}`),
            ].sort();
            if (!parentRefs.length) return;
            const key = parentRefs.join("|");
            if (!families.has(key)) families.set(key, { parentRefs, childIds: [] });
            families.get(key).childIds.push(child.id);
        });

        const connectorLayouts = [];
        families.forEach((family) => {
            const knownParentIds = family.parentRefs
                .filter((reference) => reference.startsWith("person:"))
                .map((reference) => Number(reference.slice(7)));
            const unionUnit = state.treeViewMode === "unions" && knownParentIds.length === 2
                ? rows.querySelector(`[data-union-key="${unionKeyFor(knownParentIds)}"]`)
                : null;
            const parentPoints = family.parentRefs.map((reference) => {
                const element = reference.startsWith("person:")
                    ? (unionUnit?.querySelector(`[data-person-id="${reference.slice(7)}"]`)
                        || rows.querySelector(`[data-person-id="${reference.slice(7)}"][data-primary-occurrence="true"]`))
                    : rows.querySelector(`[data-ghost-key="${reference.slice(6)}"]`);
                if (!element) return null;
                const rect = element.getBoundingClientRect();
                return {
                    x: unscaled(rect.left - stageRect.left + rect.width / 2),
                    y: unscaled(rect.bottom - stageRect.top),
                    level: Number(element.closest(".generation")?.dataset.level ?? -1),
                    personId: reference.startsWith("person:") ? Number(reference.slice(7)) : null,
                    role: reference.startsWith("ghost:") ? reference.split(":")[1] : null,
                };
            }).filter(Boolean);
            const childPoints = family.childIds.map((id) => {
                const element = rows.querySelector(`[data-person-id="${id}"][data-primary-occurrence="true"]`);
                if (!element) return null;
                const rect = element.getBoundingClientRect();
                return {
                    x: unscaled(rect.left - stageRect.left + rect.width / 2),
                    y: unscaled(rect.top - stageRect.top),
                    level: Number(element.closest(".generation")?.dataset.level ?? -1),
                    personId: id,
                };
            }).filter(Boolean);
            if (!parentPoints.length || !childPoints.length) return;

            const parentBottom = Math.max(...parentPoints.map((point) => point.y));
            const parentJunctionY = parentBottom + (parentPoints.length > 1 ? 12 : 0);
            const sourceX = parentPoints.reduce((sum, point) => sum + point.x, 0) / parentPoints.length;
            const childTop = Math.min(...childPoints.map((point) => point.y));
            connectorLayouts.push({
                parentPoints,
                childPoints,
                parentJunctionY,
                sourceX,
                childTop,
                left: Math.min(sourceX, ...childPoints.map((point) => point.x)),
                right: Math.max(sourceX, ...childPoints.map((point) => point.x)),
                lane: 0,
                laneCount: 1,
            });
        });

        const layoutsByGap = new Map();
        connectorLayouts.forEach((layout) => {
            const key = `${layout.parentPoints[0].level}:${layout.childPoints[0].level}`;
            if (!layoutsByGap.has(key)) layoutsByGap.set(key, []);
            layoutsByGap.get(key).push(layout);
        });
        layoutsByGap.forEach((layouts) => {
            const lanes = [];
            layouts.sort((a, b) => a.left - b.left).forEach((layout) => {
                let lane = lanes.findIndex((intervals) =>
                    intervals.every((interval) => layout.right + 8 < interval.left || layout.left - 8 > interval.right)
                );
                if (lane === -1) {
                    lane = lanes.length;
                    lanes.push([]);
                }
                lanes[lane].push({ left: layout.left, right: layout.right });
                layout.lane = lane;
            });
            layouts.forEach((layout) => { layout.laneCount = lanes.length; });
        });

        connectorLayouts.forEach((layout) => {
            const { parentPoints, childPoints, parentJunctionY, sourceX, childTop, left, right, lane, laneCount } = layout;
            const availableGap = Math.max(24, childTop - parentJunctionY);
            const lanePosition = (lane + 1) / (laneCount + 1);
            layout.childrenBusY = Math.max(
                parentJunctionY + 10,
                Math.min(childTop - 10, parentJunctionY + availableGap * lanePosition)
            );
            const childrenBusY = layout.childrenBusY;
            context.strokeStyle = "#9f9689";
            context.lineWidth = 1;
            context.beginPath();
            if (parentPoints.length > 1) {
                parentPoints.forEach((point) => {
                    context.moveTo(point.x, point.y);
                    context.lineTo(point.x, parentJunctionY);
                });
                context.moveTo(Math.min(...parentPoints.map((point) => point.x)), parentJunctionY);
                context.lineTo(Math.max(...parentPoints.map((point) => point.x)), parentJunctionY);
            }
            if (state.treeLineStyle === "straight") {
                childPoints.forEach((point) => {
                    context.moveTo(sourceX, parentJunctionY);
                    context.lineTo(point.x, point.y);
                });
            } else {
                context.moveTo(sourceX, parentJunctionY);
                context.lineTo(sourceX, childrenBusY);
                context.moveTo(left, childrenBusY);
                context.lineTo(right, childrenBusY);
                childPoints.forEach((point) => {
                    context.moveTo(point.x, childrenBusY);
                    context.lineTo(point.x, point.y);
                });
            }
            context.stroke();
        });

        const hoveredId = Number(state.hoveredTreePersonId);
        if (!hoveredId) return;
        const stroke = (color, draw) => {
            context.save();
            context.strokeStyle = color;
            context.lineWidth = 3;
            context.shadowColor = `${color}55`;
            context.shadowBlur = 5;
            context.beginPath();
            draw();
            context.stroke();
            context.restore();
        };
        const parentColor = (point) => {
            const gender = point.personId ? getPerson(point.personId)?.gender : null;
            if (gender === "male" || point.role === "father") return "#4f82ad";
            if (gender === "female" || point.role === "mother") return "#b76f88";
            return "#806f9c";
        };

        connectorLayouts.forEach((layout) => {
            const { parentPoints, childPoints, parentJunctionY, sourceX, childrenBusY } = layout;
            const hoveredChild = childPoints.find((point) => point.personId === hoveredId);
            if (hoveredChild) {
                parentPoints.forEach((point) => stroke(parentColor(point), () => {
                    context.moveTo(point.x, point.y);
                    context.lineTo(point.x, parentJunctionY);
                    context.lineTo(sourceX, parentJunctionY);
                }));
                stroke("#806f9c", () => {
                    context.moveTo(sourceX, parentJunctionY);
                    if (state.treeLineStyle === "straight") {
                        context.lineTo(hoveredChild.x, hoveredChild.y);
                    } else {
                        context.lineTo(sourceX, childrenBusY);
                        context.lineTo(hoveredChild.x, childrenBusY);
                        context.lineTo(hoveredChild.x, hoveredChild.y);
                    }
                });
            }

            const hoveredParents = parentPoints.filter((point) => point.personId === hoveredId);
            if (hoveredParents.length) {
                stroke("#4d8a68", () => {
                    hoveredParents.forEach((point) => {
                        context.moveTo(point.x, point.y);
                        context.lineTo(point.x, parentJunctionY);
                        context.lineTo(sourceX, parentJunctionY);
                    });
                    childPoints.forEach((point) => {
                        context.moveTo(sourceX, parentJunctionY);
                        if (state.treeLineStyle === "straight") {
                            context.lineTo(point.x, point.y);
                        } else {
                            context.lineTo(sourceX, childrenBusY);
                            context.lineTo(point.x, childrenBusY);
                            context.lineTo(point.x, point.y);
                        }
                    });
                });
            }
        });
    }

    function drawFreeConnectors(context, stageRect, unscaled) {
        const visiblePersonIds = new Set(focusedPeople.map((person) => person.id));
        const cardRect = (id) => {
            const card = rows.querySelector(`[data-person-id="${id}"][data-primary-occurrence="true"]`);
            if (!card) return null;
            const rect = card.getBoundingClientRect();
            const left = unscaled(rect.left - stageRect.left);
            const top = unscaled(rect.top - stageRect.top);
            const width = unscaled(rect.width);
            const height = unscaled(rect.height);
            return { left, top, right: left + width, bottom: top + height, cx: left + width / 2, cy: top + height / 2 };
        };
        const edgePoint = (from, to) => {
            const dx = to.cx - from.cx;
            const dy = to.cy - from.cy;
            if (Math.abs(dx) > Math.abs(dy)) return { x: dx > 0 ? from.right : from.left, y: from.cy };
            return { x: from.cx, y: dy > 0 ? from.bottom : from.top };
        };
        const drawPath = (first, second, color, width, dashed = false) => {
            const start = edgePoint(first, second);
            const end = edgePoint(second, first);
            context.save();
            context.strokeStyle = color;
            context.lineWidth = width;
            context.setLineDash(dashed ? [5, 5] : []);
            if (width > 1) {
                context.shadowColor = `${color}55`;
                context.shadowBlur = 5;
            }
            context.beginPath();
            context.moveTo(start.x, start.y);
            if (state.treeLineStyle === "straight") {
                context.lineTo(end.x, end.y);
            } else if (Math.abs(end.x - start.x) > Math.abs(end.y - start.y)) {
                const middleX = (start.x + end.x) / 2;
                context.lineTo(middleX, start.y);
                context.lineTo(middleX, end.y);
                context.lineTo(end.x, end.y);
            } else {
                const middleY = (start.y + end.y) / 2;
                context.lineTo(start.x, middleY);
                context.lineTo(end.x, middleY);
                context.lineTo(end.x, end.y);
            }
            context.stroke();
            context.restore();
        };
        const hoveredId = Number(state.hoveredTreePersonId);
        state.relationships.forEach((relation) => {
            if (!visiblePersonIds.has(relation.person1_id) || !visiblePersonIds.has(relation.person2_id)) return;
            const first = cardRect(relation.person1_id);
            const second = cardRect(relation.person2_id);
            if (!first || !second) return;
            const highlighted = hoveredId === relation.person1_id || hoveredId === relation.person2_id;
            let color = "#9f9689";
            let dashed = relation.type === "spouse";
            if (highlighted && relation.type === "spouse") color = "#bb7a2f";
            if (highlighted && relation.type === "parent") {
                if (hoveredId === relation.person1_id) color = "#4d8a68";
                else color = getPerson(relation.person1_id)?.gender === "female" ? "#b76f88" : "#4f82ad";
            }
            drawPath(first, second, color, highlighted ? 3 : 1, highlighted ? false : dashed);
        });
    }

    function applyTransform() {
        stage.style.transform = `translate(${state.x}px, ${state.y}px) scale(${state.scale})`;
        $("#zoomValue").textContent = `${Math.round(state.scale * 100)}%`;
        requestAnimationFrame(drawConnectors);
    }

    function resetView() {
        const availableWidth = viewport.clientWidth - 24;
        const availableHeight = viewport.clientHeight - 24;
        state.scale = Math.max(.42, Math.min(1, availableWidth / rows.scrollWidth, availableHeight / rows.scrollHeight));
        state.x = Math.max(12, (viewport.clientWidth - rows.scrollWidth * state.scale) / 2);
        state.y = 12;
        applyTransform();
    }

    function zoom(delta, centerX = viewport.clientWidth / 2, centerY = viewport.clientHeight / 2) {
        const previous = state.scale;
        state.scale = Math.min(1.55, Math.max(.38, state.scale + delta));
        const ratio = state.scale / previous;
        state.x = centerX - (centerX - state.x) * ratio;
        state.y = centerY - (centerY - state.y) * ratio;
        applyTransform();
    }

    let pointer = null;
    let startX = 0;
    let startY = 0;
    let originX = 0;
    let originY = 0;
    viewport.addEventListener("pointerdown", (event) => {
        const touchPan = event.pointerType === "touch" && event.isPrimary;
        const desktopPan = event.pointerType !== "touch" && event.button === 1;
        if (!touchPan && !desktopPan) return;
        if (desktopPan) event.preventDefault();
        pointer = event.pointerId;
        startX = event.clientX;
        startY = event.clientY;
        originX = state.x;
        originY = state.y;
        state.dragged = false;
        viewport.setPointerCapture(pointer);
        viewport.classList.add("dragging");
    });
    viewport.addEventListener("pointermove", (event) => {
        if (event.pointerId !== pointer) return;
        const dx = event.clientX - startX;
        const dy = event.clientY - startY;
        if (Math.abs(dx) + Math.abs(dy) > 5) state.dragged = true;
        state.x = originX + dx;
        state.y = originY + dy;
        applyTransform();
    });
    const endPan = (event) => {
        if (event.pointerId !== pointer) return;
        pointer = null;
        viewport.classList.remove("dragging");
        setTimeout(() => { state.dragged = false; }, 0);
    };
    viewport.addEventListener("pointerup", endPan);
    viewport.addEventListener("pointercancel", endPan);
    viewport.addEventListener("auxclick", (event) => {
        if (event.button === 1) event.preventDefault();
    });
    viewport.addEventListener("wheel", (event) => {
        event.preventDefault();
        if (event.ctrlKey || event.metaKey) {
            const rect = viewport.getBoundingClientRect();
            zoom(event.deltaY > 0 ? -.08 : .08, event.clientX - rect.left, event.clientY - rect.top);
            return;
        }

        if (event.shiftKey) {
            state.x -= event.deltaY || event.deltaX;
        } else {
            state.x -= event.deltaX;
            state.y -= event.deltaY;
        }
        applyTransform();
    }, { passive: false });
    $("#zoomIn").addEventListener("click", () => zoom(.1));
    $("#zoomOut").addEventListener("click", () => zoom(-.1));
    $("#resetView").addEventListener("click", resetView);
    window.addEventListener("resize", () => { sizeStage(); drawConnectors(); });
    requestAnimationFrame(() => { sizeStage(); resetView(); drawConnectors(); });
}

function ancestorLineOf(personId) {
    const ids = new Set();
    const queue = [Number(personId)];
    while (queue.length) {
        const id = queue.shift();
        if (!id || ids.has(id)) continue;
        ids.add(id);
        parentsOf(id).forEach((parent) => {
            if (!ids.has(parent.id)) queue.push(parent.id);
        });
    }
    return state.people.filter((person) => ids.has(person.id));
}

function setupTreeContextMenu(rows) {
    const menu = document.createElement("div");
    menu.className = "tree-context-menu";
    menu.hidden = true;
    menu.setAttribute("role", "menu");
    menu.innerHTML = `
        <button type="button" role="menuitem" data-action="focus">Дерево от меня</button>
        <button type="button" role="menuitem" data-action="person-identity" hidden>Имена и титулы</button>
        ${canEditArchive() ? `
            <button class="menu-section-start" type="button" role="menuitem" data-action="add-sister">Добавить сестру</button>
            <button type="button" role="menuitem" data-action="add-brother">Добавить брата</button>
            <button type="button" role="menuitem" data-action="set-father">Указать отца</button>
            <button type="button" role="menuitem" data-action="set-mother">Указать мать</button>
            <button type="button" role="menuitem" data-action="set-spouse">Указать супруга</button>
            <button class="menu-section-start" type="button" role="menuitem" data-action="main-branch">Сделать главной ветвью</button>
            <button type="button" role="menuitem" data-action="family-head">Назначить главой семьи</button>
        ` : ""}
    `;
    document.body.append(menu);

    let personId = null;
    const hide = () => {
        menu.hidden = true;
        personId = null;
    };
    const show = (card, clientX, clientY) => {
        personId = Number(card.dataset.personId);
        const mainBranchButton = menu.querySelector('[data-action="main-branch"]');
        const familyHeadButton = menu.querySelector('[data-action="family-head"]');
        const parents = parentsOf(personId);
        const person = getPerson(personId);
        menu.querySelector('[data-action="person-identity"]').hidden = !hasPersonIdentity(person);
        const fatherButton = menu.querySelector('[data-action="set-father"]');
        const motherButton = menu.querySelector('[data-action="set-mother"]');
        const spouseButton = menu.querySelector('[data-action="set-spouse"]');
        if (fatherButton) fatherButton.hidden = parents.some((parent) => parent.gender === "male");
        if (motherButton) motherButton.hidden = parents.some((parent) => parent.gender === "female");
        if (spouseButton) {
            spouseButton.textContent = person?.gender === "male"
                ? "Указать жену" : (person?.gender === "female" ? "Указать мужа" : "Указать супруга/супругу");
        }
        if (mainBranchButton) {
            mainBranchButton.textContent = Number(state.archiveSettings.main_branch_person_id) === personId
                ? "Убрать главную ветвь" : "Сделать главной ветвью";
        }
        if (familyHeadButton) {
            familyHeadButton.textContent = Number(state.archiveSettings.family_head_person_id) === personId
                ? "Снять статус главы семьи" : "Назначить главой семьи";
        }
        menu.hidden = false;
        menu.style.left = "0";
        menu.style.top = "0";
        const bounds = menu.getBoundingClientRect();
        menu.style.left = `${Math.max(8, Math.min(clientX, innerWidth - bounds.width - 8))}px`;
        menu.style.top = `${Math.max(8, Math.min(clientY, innerHeight - bounds.height - 8))}px`;
        menu.querySelector("button").focus();
    };

    rows.addEventListener("contextmenu", (event) => {
        const card = event.target.closest(".person-card[data-person-id]");
        if (!card) return;
        event.preventDefault();
        show(card, event.clientX, event.clientY);
    });
    rows.addEventListener("keydown", (event) => {
        if (event.key !== "ContextMenu" && !(event.shiftKey && event.key === "F10")) return;
        const card = event.target.closest(".person-card[data-person-id]");
        if (!card) return;
        event.preventDefault();
        const rect = card.getBoundingClientRect();
        show(card, rect.left + 20, rect.top + 20);
    });
    menu.addEventListener("click", async (event) => {
        const button = event.target.closest("button[data-action]");
        if (!button || !personId) return;
        const action = button.dataset.action;
        const person = getPerson(personId);
        if (action === "focus") {
            location.hash = `from=${personId}`;
            location.reload();
            return;
        }
        if (action === "person-identity") {
            hide();
            showPersonIdentity(person);
            return;
        }
        if (action === "add-sister" || action === "add-brother") {
            hide();
            startSiblingCreation(person, action === "add-sister" ? "female" : "male");
            return;
        }
        if (action === "set-father" || action === "set-mother") {
            hide();
            openParentChooser({ role: action === "set-father" ? "father" : "mother", child: person });
            return;
        }
        if (action === "set-spouse") {
            hide();
            openSpouseChooser(person);
            return;
        }
        if (!['main-branch', 'family-head'].includes(action)) return;
        const field = action === "main-branch" ? "main_branch_person_id" : "family_head_person_id";
        const currentId = Number(state.archiveSettings[field]);
        button.disabled = true;
        try {
            await api("/api/tree-settings", {
                method: "PUT",
                body: JSON.stringify({ [field]: currentId === personId ? null : personId }),
            });
            location.reload();
        } catch (error) {
            button.disabled = false;
            hide();
            notify(error.message, true);
        }
    });
    document.addEventListener("pointerdown", (event) => {
        if (!menu.contains(event.target)) hide();
    });
    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") hide();
    });
    window.addEventListener("blur", hide);
}

function missingParentGhosts(child) {
    if (!state.showGhostCards) return [];
    const parents = parentsOf(child.id);
    const ghosts = [];
    if (!parents.some((parent) => parent.gender === "male")) {
        ghosts.push({ role: "father", child });
    }
    if (!parents.some((parent) => parent.gender === "female")) {
        ghosts.push({ role: "mother", child });
    }
    return ghosts;
}

function createGhostCard(ghost) {
    const relationLabel = ghost.role === "father" ? "отец" : "мать";
    const label = canEditArchive()
        ? `Добавить ${relationLabel === "отец" ? "отца" : "мать"}`
        : `Неизвестн${ghost.role === "father" ? "ый отец" : "ая мать"}`;
    const card = document.createElement(canEditArchive() ? "button" : "div");
    if (canEditArchive()) card.type = "button";
    card.className = `person-card ghost-card ghost-${ghost.role}`;
    card.dataset.ghostKey = `${ghost.role}:${ghost.child.id}`;
    card.setAttribute("aria-label", `${label} для ${fullName(ghost.child)}`);
    card.innerHTML = `
        <span class="avatar ghost-avatar">?</span>
        <strong>${label}</strong>
        <small>Родитель не указан</small>
        <span class="ghost-action">${canEditArchive() ? "＋ создать запись" : "неизвестный родитель"}</span>
    `;
    if (canEditArchive()) {
        card.addEventListener("click", (event) => {
            if (state.dragged) return;
            event.preventDefault();
            openParentChooser(ghost);
        });
    }
    return card;
}

function spouseComponent(startPerson, allowedIds, alreadyRendered) {
    const result = [];
    const queued = [startPerson];
    const visited = new Set();

    while (queued.length) {
        const person = queued.shift();
        if (!person || visited.has(person.id) || alreadyRendered.has(person.id) || !allowedIds.has(person.id)) continue;
        visited.add(person.id);
        result.push(person);
        spousesOf(person.id).forEach((spouse) => {
            if (!visited.has(spouse.id) && allowedIds.has(spouse.id) && !alreadyRendered.has(spouse.id)) {
                queued.push(spouse);
            }
        });
    }

    return result.sort((a, b) => {
        if (a.id === startPerson.id) return -1;
        if (b.id === startPerson.id) return 1;
        return (a.birth_date || "").localeCompare(b.birth_date || "");
    });
}

function areSpouses(firstId, secondId) {
    return state.relationships.some((relation) =>
        relation.type === "spouse"
        && ((relation.person1_id === Number(firstId) && relation.person2_id === Number(secondId))
            || (relation.person1_id === Number(secondId) && relation.person2_id === Number(firstId)))
    );
}

function shareAChild(firstId, secondId) {
    const secondChildren = new Set(childrenOf(secondId).map((child) => child.id));
    return childrenOf(firstId).some((child) => secondChildren.has(child.id));
}

function orderSpouseComponent(group, parentOrder) {
    if (group.length < 3) return group;
    const members = new Map(group.map((person) => [person.id, person]));
    const neighbors = new Map(group.map((person) => [
        person.id,
        spousesOf(person.id).filter((spouse) => members.has(spouse.id)).map((spouse) => spouse.id),
    ]));
    const edgeCount = [...neighbors.values()].reduce((sum, ids) => sum + ids.length, 0) / 2;
    const endpoints = group.filter((person) => (neighbors.get(person.id)?.length || 0) <= 1);
    const isPath = edgeCount === group.length - 1
        && endpoints.length === 2
        && [...neighbors.values()].every((ids) => ids.length <= 2);
    const ancestryRank = (person) => {
        const ranks = parentsOf(person.id)
            .map((parent) => parentOrder.get(parent.id))
            .filter((rank) => Number.isFinite(rank));
        if (ranks.length) return ranks.reduce((sum, rank) => sum + rank, 0) / ranks.length;
        return 10000 + (Number(year(person.birth_date)) || 9999) + person.id / 10000;
    };

    if (isPath) {
        const start = [...endpoints].sort((left, right) => ancestryRank(left) - ancestryRank(right))[0];
        const ordered = [];
        let previousId = null;
        let currentId = start.id;
        while (currentId !== null) {
            ordered.push(members.get(currentId));
            const nextId = (neighbors.get(currentId) || []).find((id) => id !== previousId) ?? null;
            previousId = currentId;
            currentId = nextId;
        }
        return ordered;
    }

    const hub = [...group].sort((left, right) =>
        (neighbors.get(right.id)?.length || 0) - (neighbors.get(left.id)?.length || 0)
    )[0];
    const directSpouses = (neighbors.get(hub.id) || [])
        .map((id) => members.get(id))
        .sort((left, right) => ancestryRank(left) - ancestryRank(right));
    const ordered = directSpouses.length ? [directSpouses.shift(), hub, ...directSpouses] : [hub];
    group
        .filter((person) => !ordered.some((member) => member.id === person.id))
        .sort((left, right) => ancestryRank(left) - ancestryRank(right))
        .forEach((person) => ordered.push(person));
    return ordered;
}

function unionKeyFor(personIds) {
    return `union:${[...personIds].map(Number).sort((a, b) => a - b).join(":")}`;
}

function primaryUnionMap(people) {
    const visibleIds = new Set(people.map((person) => person.id));
    const result = new Map();
    people.forEach((person) => {
        const partners = new Map();
        spousesOf(person.id).filter((spouse) => visibleIds.has(spouse.id))
            .forEach((spouse) => partners.set(spouse.id, spouse));
        childrenOf(person.id).forEach((child) => {
            parentsOf(child.id)
                .filter((parent) => parent.id !== person.id && visibleIds.has(parent.id))
                .forEach((parent) => partners.set(parent.id, parent));
        });
        if (!partners.size) {
            result.set(person.id, unionKeyFor([person.id]));
            return;
        }
        const ranked = [...partners.values()].map((partner) => {
            const sharedChildren = childrenOf(person.id).filter((child) =>
                parentsOf(child.id).some((parent) => parent.id === partner.id)
            ).length;
            const ancestry = parentsOf(partner.id).length + parentsOf(person.id).length;
            return { key: unionKeyFor([person.id, partner.id]), score: sharedChildren * 100 + ancestry };
        }).sort((left, right) => right.score - left.score || left.key.localeCompare(right.key));
        result.set(person.id, ranked[0].key);
    });
    return result;
}

function lineageIds(personId) {
    const result = new Set();
    const rootId = Number(personId);
    if (!rootId) return result;
    result.add(rootId);
    const walk = (initialIds, nextPeople) => {
        const queue = [...initialIds];
        const visited = new Set();
        while (queue.length) {
            const id = queue.shift();
            if (!id || visited.has(id)) continue;
            visited.add(id);
            result.add(id);
            nextPeople(id).forEach((person) => queue.push(person.id));
        }
    };
    walk(parentsOf(rootId).map((person) => person.id), parentsOf);
    walk(childrenOf(rootId).map((person) => person.id), childrenOf);
    return result;
}

function createTreeCard(person, options = {}) {
    const canEdit = canEditArchive();
    const opensIdentity = !canEdit && hasPersonIdentity(person);
    const card = document.createElement(canEdit ? "a" : opensIdentity ? "button" : "div");
    if (canEdit) card.href = treePath(`/people/${person.id}/edit`);
    if (opensIdentity) card.type = "button";
    const title = activePersonTitle(person);
    const description = person.occupation || person.birth_place || (title ? "" : "?");
    card.className = `person-card accent-${person.accent}${isDeceased(person) ? " deceased" : ""}${person.photo_path ? " has-photo" : ""}${options.duplicate ? " duplicate-person" : ""}${options.mainBranch ? " main-branch-person" : ""}${Number(state.archiveSettings.family_head_person_id) === person.id ? " family-head-person" : ""}`;
    card.dataset.personId = String(person.id);
    card.dataset.cardKey = options.cardKey || `person:${person.id}`;
    card.dataset.primaryOccurrence = options.primary === false ? "false" : "true";
    card.innerHTML = `
        ${person.photo_path ? `<span class="tree-card-photo"><img src="${escapeHtml(person.photo_path)}" alt=""></span>` : ""}
        <span class="status"></span>
        ${Number(state.currentAccount?.person_id) === person.id ? '<span class="self-badge">Я</span>' : ""}
        ${Number(state.archiveSettings.family_head_person_id) === person.id ? '<span class="family-head-badge">Глава семьи</span>' : ""}
        ${options.duplicate ? '<span class="duplicate-badge" title="Повтор карточки в другом семейном союзе">↗</span>' : ""}
        <span class="tree-card-content">
            ${person.photo_path ? "" : personAvatar(person, "avatar")}
            <strong>${escapeHtml(person.first_name)}</strong>
            ${person.patronymic ? `<small class="patronymic">${escapeHtml(person.patronymic)}</small>` : ""}
            <strong class="surname">${escapeHtml(person.last_name)}</strong>
            ${title ? `<small class="person-title-summary">${escapeHtml(title)}</small>` : ""}
            ${description ? `<small>${escapeHtml(description)}</small>` : ""}
            <span class="years">${treeYearsText(person)}</span>
        </span>
    `;
    card.addEventListener("click", (event) => {
        if (state.dragged || state.freeLayoutEditing) event.preventDefault();
        else if (opensIdentity) showPersonIdentity(person);
    });
    return card;
}

async function init() {
    setupMenu();
    setupTreeSwitcher();
    setupPersonTransfer();
    setupConfirmDialog();
    setupParentChooser();
    setupSpouseChooser();
    setupSiblingChooser();
    if (!["dashboard", "people", "editor", "tree"].includes(route)) return;
    try {
        await loadData();
        if (route === "dashboard") renderDashboard();
        if (route === "people") setupPeople();
        if (route === "editor") setupEditor();
        if (route === "tree") setupTree();
        const notice = new URLSearchParams(location.search);
        if (notice.has("saved")) notify("Изменения сохранены");
        if (notice.has("deleted")) notify("Запись и семейные связи удалены");
        if (notice.has("imported")) notify("Данные человека импортированы");
        if (notice.has("tree_deleted")) {
            notify("Дерево удалено");
            notice.delete("tree_deleted");
            history.replaceState(null, "", location.pathname + (notice.size ? `?${notice}` : "") + location.hash);
        }
    } catch (error) {
        notify(error.message, true);
    }
}

init();
