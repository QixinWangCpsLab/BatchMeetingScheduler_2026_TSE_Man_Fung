(function () {
    function carriedNote() {
        let note = "";
        try {
            note = sessionStorage.getItem("bms.student-note") || "";
            if (note) {
                sessionStorage.removeItem("bms.student-note");
            }
        } catch (e) {
            return;
        }
        if (!note) {
            return;
        }
        const slot = document.getElementById("times-error");
        if (slot) {
            slot.hidden = false;
            slot.textContent = note;
            return;
        }
        if (window.toast) {
            window.toast(note, "danger");
        }
    }

    document.addEventListener("DOMContentLoaded", function () {
        carriedNote();
        const form = document.getElementById("times-form");
        if (!form) {
            return;
        }
        const list = document.getElementById("time-list");
        const live = document.getElementById("rank-live");
        const error = document.getElementById("times-error");
        const addSelect = document.getElementById("add-time");
        const addButton = document.getElementById("add-time-button");
        const addRow = document.getElementById("add-row");
        const none = document.getElementById("no-open-time");
        const limit = parseInt(form.dataset.limit || "0", 10);
        const catalogNode = document.getElementById("open-times");
        let catalog = null;
        if (catalogNode) {
            try {
                catalog = JSON.parse(catalogNode.textContent || "[]");
            } catch (e) {
                catalog = null;
            }
        }
        if (!Array.isArray(catalog)) {
            catalog = null;
        }

        const saved = document.querySelector(".is-just-saved");
        if (saved) {
            window.setTimeout(function () {
                saved.classList.remove("is-just-saved");
            }, 1300);
        }

        function rows() {
            return Array.prototype.slice.call(list.querySelectorAll(".time-row"));
        }

        function chosenIds() {
            return rows().map(function (row) {
                const input = row.querySelector('input[name="choices[]"]');
                return input ? input.value : "";
            });
        }

        function showError(message) {
            if (!error) {
                return;
            }
            if (!message) {
                error.hidden = true;
                error.textContent = "";
                return;
            }
            error.hidden = false;
            error.textContent = message;
        }

        function refill() {
            if (!addSelect || catalog === null) {
                return;
            }
            const taken = {};
            chosenIds().forEach(function (id) {
                taken[id] = true;
            });
            const previous = addSelect.value;
            addSelect.replaceChildren();
            catalog.forEach(function (item) {
                if (!item || taken[item.id]) {
                    return;
                }
                const option = document.createElement("option");
                option.value = item.id;
                option.textContent = item.phrase || "";
                addSelect.appendChild(option);
            });
            const empty = addSelect.options.length === 0;
            const atLimit = limit > 0 && rows().length >= limit;
            if (addRow) {
                addRow.hidden = empty;
            }
            if (none) {
                none.hidden = !empty;
            }
            addSelect.disabled = atLimit || empty;
            if (addButton) {
                addButton.disabled = atLimit || empty;
            }
            if (previous && !taken[previous]) {
                addSelect.value = previous;
            }
        }

        function renumber(updateSelect) {
            const items = rows();
            items.forEach(function (row, index) {
                const rank = row.querySelector(".time-rank");
                if (rank) {
                    rank.textContent = String(index + 1);
                }
            });
            if (updateSelect) {
                refill();
            }
        }

        function announce(row) {
            if (!live || !row) {
                return;
            }
            const index = rows().indexOf(row);
            live.textContent = (row.dataset.phrase || "") + " is now " + (index + 1) + ".";
        }

        function buildRow(id, phrase) {
            const row = document.createElement("li");
            row.className = "time-row";
            row.dataset.phrase = phrase;
            const handle = document.createElement("span");
            handle.className = "time-handle";
            handle.setAttribute("aria-hidden", "true");
            const rank = document.createElement("span");
            rank.className = "time-rank";
            const text = document.createElement("span");
            text.className = "time-phrase";
            text.textContent = phrase;
            const actions = document.createElement("span");
            actions.className = "time-actions";
            const remove = document.createElement("button");
            remove.type = "button";
            remove.className = "time-remove";
            remove.textContent = "Remove";
            actions.append(remove);
            const input = document.createElement("input");
            input.type = "hidden";
            input.name = "choices[]";
            input.value = id;
            row.append(handle, rank, text, actions, input);
            return row;
        }

        list.addEventListener("click", function (event) {
            if (suppressClick) {
                suppressClick = false;
                event.preventDefault();
                return;
            }
            const button = event.target.closest("button");
            if (!button || !list.contains(button)) {
                return;
            }
            const row = button.closest(".time-row");
            if (!row) {
                return;
            }
            if (button.classList.contains("time-remove")) {
                const neighbor = row.nextElementSibling && row.nextElementSibling.classList.contains("time-row")
                    ? row.nextElementSibling
                    : (row.previousElementSibling && row.previousElementSibling.classList.contains("time-row")
                        ? row.previousElementSibling
                        : null);
                row.remove();
                renumber(true);
                showError("");
                if (neighbor) {
                    const remove = neighbor.querySelector(".time-remove");
                    if (remove) {
                        remove.focus();
                    }
                } else if (addSelect && !addSelect.disabled && addRow && !addRow.hidden) {
                    addSelect.focus();
                }
            }
        });

        if (addButton) {
            addButton.addEventListener("click", function () {
                if (!addSelect || addSelect.disabled || addSelect.value === "") {
                    return;
                }
                const option = addSelect.selectedOptions[0];
                const phrase = option ? option.textContent : "";
                const row = buildRow(addSelect.value, phrase);
                list.appendChild(row);
                renumber(true);
                showError("");
                announce(row);
                if (addSelect && !addSelect.disabled && addRow && !addRow.hidden) {
                    addSelect.focus();
                } else {
                    const next = document.getElementById("save-times") || document.getElementById("change-times-open");
                    if (next) {
                        next.focus();
                    }
                }
            });
        }

        form.addEventListener("keydown", function (event) {
            if (event.key === "Enter" && event.target && event.target.tagName === "SELECT") {
                event.preventDefault();
                if (addButton && !addButton.disabled) {
                    addButton.click();
                }
            }
        });

        let drag = null;
        let suppressClick = false;

        function paintRanks() {
            rows().forEach(function (row, index) {
                const rank = row.querySelector(".time-rank");
                if (rank) {
                    rank.textContent = String(index + 1);
                }
            });
        }

        function endDrag(event) {
            if (!drag || (event && event.pointerId !== drag.pointerId)) {
                return;
            }
            const row = drag.row;
            const startIndex = drag.startIndex;
            const wasActive = drag.active;
            row.classList.remove("is-dragging");
            drag = null;
            if (!wasActive) {
                return;
            }
            suppressClick = true;
            window.setTimeout(function () {
                suppressClick = false;
            }, 50);
            renumber(false);
            if (rows().indexOf(row) !== startIndex) {
                announce(row);
            }
        }

        document.addEventListener("pointerdown", function (event) {
            if (event.button !== 0 || !list.contains(event.target)) {
                return;
            }
            if (event.target.closest("button")) {
                return;
            }
            const row = event.target.closest(".time-row");
            if (!row) {
                return;
            }
            drag = {
                row: row,
                pointerId: event.pointerId,
                startY: event.clientY,
                startIndex: rows().indexOf(row),
                active: false
            };
        });

        document.addEventListener("pointermove", function (event) {
            if (!drag || event.pointerId !== drag.pointerId) {
                return;
            }
            if (!drag.active) {
                if (Math.abs(event.clientY - drag.startY) < 6) {
                    return;
                }
                drag.active = true;
                drag.row.classList.add("is-dragging");
                if (drag.row.setPointerCapture) {
                    try {
                        drag.row.setPointerCapture(event.pointerId);
                    } catch (e) {
                        /* The pointer can already be gone. The document listeners still finish the drag. */
                    }
                }
            }
            event.preventDefault();
            let guard = rows().length + 1;
            let moved = false;
            while (guard > 0) {
                guard -= 1;
                const items = rows();
                const index = items.indexOf(drag.row);
                if (index > 0) {
                    const prev = items[index - 1];
                    const box = prev.getBoundingClientRect();
                    if (event.clientY < box.top + box.height / 2) {
                        list.insertBefore(drag.row, prev);
                        moved = true;
                        continue;
                    }
                }
                if (index >= 0 && index < items.length - 1) {
                    const next = items[index + 1];
                    const box = next.getBoundingClientRect();
                    if (event.clientY > box.top + box.height / 2) {
                        list.insertBefore(drag.row, next.nextElementSibling);
                        moved = true;
                        continue;
                    }
                }
                break;
            }
            if (moved) {
                paintRanks();
            }
        }, { passive: false });

        document.addEventListener("pointerup", endDrag);
        document.addEventListener("pointercancel", endDrag);

        function setBusy(button, on) {
            if (!button) {
                return;
            }
            if (on) {
                if (!button.dataset.original) {
                    button.dataset.original = button.textContent;
                }
                button.disabled = true;
                button.replaceChildren();
                const spin = document.createElement("span");
                spin.className = "spinner-border spinner-border-sm";
                spin.setAttribute("role", "status");
                spin.setAttribute("aria-hidden", "true");
                button.append(spin, document.createTextNode(" Saving"));
                return;
            }
            button.textContent = button.dataset.original || "Save times";
            button.disabled = false;
        }

        function closeModal() {
            const modal = document.getElementById("change-times");
            if (!modal || !window.bootstrap || !window.bootstrap.Modal) {
                return;
            }
            const instance = window.bootstrap.Modal.getOrCreateInstance(modal);
            // Bootstrap ignores hide() while the dialog is still opening.
            const opening = instance._isTransitioning || !instance._isShown;
            if (opening) {
                modal.addEventListener("shown.bs.modal", function () {
                    instance.hide();
                }, { once: true });
                return;
            }
            instance.hide();
        }

        function validate() {
            const items = rows();
            if (items.length === 0) {
                showError("Choose at least one time.");
                return false;
            }
            const taken = items.some(function (row) {
                return row.dataset.taken === "1";
            });
            if (taken) {
                showError("That time is already taken. Remove it and choose another.");
                return false;
            }
            showError("");
            return true;
        }

        form.addEventListener("submit", function (event) {
            event.preventDefault();
            if (form.dataset.busy === "1") {
                return;
            }
            if (!validate()) {
                closeModal();
                if (error && !error.hidden) {
                    error.focus();
                }
                return;
            }
            const button = event.submitter
                || form.querySelector('[type="submit"]')
                || document.getElementById("change-times-submit");
            form.dataset.busy = "1";
            form.setAttribute("aria-busy", "true");
            setBusy(button, true);
            const payload = new FormData(form);
            fetch(form.getAttribute("action") || window.location.href, {
                method: "POST",
                headers: { Accept: "application/json", "X-Requested-With": "fetch" },
                body: payload,
                credentials: "same-origin"
            }).then(function (response) {
                return response.json().catch(function () {
                    return null;
                });
            }).then(function (data) {
                if (!data) {
                    throw new Error("network");
                }
                if (data.redirect) {
                    if (!data.ok && data.message) {
                        try {
                            sessionStorage.setItem("bms.student-note", data.message);
                        } catch (e) {
                            /* The next page still loads when storage is blocked. */
                        }
                    }
                    window.location.href = data.redirect;
                    return;
                }
                showError(data.message || "Not saved. Check the connection and try again.");
                closeModal();
                if (error && !error.hidden) {
                    error.focus();
                }
                form.dataset.busy = "0";
                form.setAttribute("aria-busy", "false");
                setBusy(button, false);
            }).catch(function () {
                if (window.toast) {
                    window.toast("Not saved. Check the connection and try again.", "danger");
                }
                form.dataset.busy = "0";
                form.setAttribute("aria-busy", "false");
                setBusy(button, false);
            });
        });

        const modal = document.getElementById("change-times");
        const opener = document.getElementById("change-times-open");
        const cancel = document.getElementById("change-cancel");
        if (modal) {
            modal.addEventListener("shown.bs.modal", function () {
                if (cancel) {
                    cancel.focus();
                }
            });
            modal.addEventListener("hidden.bs.modal", function () {
                if (opener) {
                    opener.focus();
                }
            });
        }

        renumber(true);
    });
})();
