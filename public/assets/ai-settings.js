document.addEventListener("DOMContentLoaded", () => {
    const button = $("#loadChatGptModels");
    const key = button.form.elements.chatgpt_api_key;
    const model = button.form.elements.chatgpt_model;
    const options = $("#chatGptModelOptions");
    const list = $("#chatGptModelList");
    const status = $("#chatGptModelsStatus");
    const cancelRef = button.form.elements.chatgpt_remove_key;
    let revision = 0;

    const clearList = () => {
        revision++;
        options.hidden = true;
        list.replaceChildren();
        status.textContent = "";
    };
    key.addEventListener("input", clearList);
    cancelRef?.addEventListener("change", clearList);
    model.addEventListener("input", () => {
        if (!options.hidden) list.value = model.value;
    });
    list.addEventListener("change", () => {
        if (list.value) model.value = list.value;
    });

    button.addEventListener("click", async () => {
        clearList();
        if (cancelRef?.checked && !key.value.trim()) {
            status.textContent = "Введите новый ключ OpenAI, чтобы получить список моделей.";
            return;
        }
        const currentRevision = revision;
        button.disabled = true;
        status.classList.remove("error");
        status.textContent = "Загружаем модели OpenAI…";
        try {
            const { models } = await api("/api/ai/chatgpt/models", {
                method: "POST",
                body: JSON.stringify({ key: key.value.trim() }),
            });
            if (revision !== currentRevision) return;
            if (!models.length) {
                status.textContent = "OpenAI не вернул доступных моделей для этого ключа.";
                return;
            }
            list.replaceChildren(new Option("Выберите модель", ""), ...models.map((id) => new Option(id, id)));
            list.value = models.includes(model.value) ? model.value : "";
            options.hidden = false;
            status.textContent = "";
            list.focus();
        } catch (error) {
            if (revision !== currentRevision) return;
            status.textContent = error.message;
            status.classList.add("error");
        } finally {
            button.disabled = false;
        }
    });
    button.disabled = false;
});
