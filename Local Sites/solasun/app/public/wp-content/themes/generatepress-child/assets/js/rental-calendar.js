(function () {
  const config = window.SolaSunRentalCalendar;
  const calendar = document.querySelector("[data-rental-calendar]");

  if (!config || !calendar || !Array.isArray(config.weeks) || !config.weeks.length) {
    return;
  }

  const weekAvailability = new Map(
    config.weeks.map((week) => [week.start, Boolean(week.available)]),
  );
  const form = calendar.closest("form.cart");
  const monthLabel = calendar.querySelector("[data-calendar-month]");
  const weekdays = calendar.querySelector("[data-calendar-weekdays]");
  const days = calendar.querySelector("[data-calendar-days]");
  const previousButton = calendar.querySelector("[data-calendar-prev]");
  const nextButton = calendar.querySelector("[data-calendar-next]");
  const selectionLabel = document.querySelector("[data-rental-selection]");
  const totalLabel = document.querySelector("[data-rental-total]");
  const addButton = form ? form.querySelector(".single_add_to_cart_button") : null;
  const selectedWeeks = new Set();
  const firstWeek = parseDate(config.weeks[0].start);
  const lastWeek = parseDate(config.weeks[config.weeks.length - 1].start);
  const firstMonth = new Date(firstWeek.getFullYear(), firstWeek.getMonth(), 1);
  const lastMonth = new Date(lastWeek.getFullYear(), lastWeek.getMonth(), 1);
  const hasAvailableWeeks = config.weeks.some((week) => week.available);
  let visibleMonth = new Date(firstMonth);

  function parseDate(value) {
    return new Date(value + "T12:00:00");
  }

  function formatDate(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, "0");
    const day = String(date.getDate()).padStart(2, "0");

    return `${year}-${month}-${day}`;
  }

  function monthKey(date) {
    return date.getFullYear() * 12 + date.getMonth();
  }

  function weekStart(date) {
    const monday = new Date(date);
    const dayFromMonday = (monday.getDay() + 6) % 7;

    monday.setDate(monday.getDate() - dayFromMonday);

    return formatDate(monday);
  }

  function dateLabel(date, options) {
    return new Intl.DateTimeFormat(config.locale, options).format(date);
  }

  function renderWeekdays() {
    weekdays.replaceChildren();

    config.weekdays.forEach((day) => {
      const label = document.createElement("span");
      label.textContent = day;
      weekdays.append(label);
    });
  }

  function renderDays() {
    const firstOfMonth = new Date(
      visibleMonth.getFullYear(),
      visibleMonth.getMonth(),
      1,
    );
    const dayOffset = (firstOfMonth.getDay() + 6) % 7;
    const daysInMonth = new Date(
      visibleMonth.getFullYear(),
      visibleMonth.getMonth() + 1,
      0,
    ).getDate();
    const rowCount = Math.ceil((dayOffset + daysInMonth) / 7);
    const gridStart = new Date(
      visibleMonth.getFullYear(),
      visibleMonth.getMonth(),
      1 - dayOffset,
    );

    days.replaceChildren();

    for (let index = 0; index < rowCount * 7; index += 1) {
      const date = new Date(gridStart);
      date.setDate(gridStart.getDate() + index);

      const dayInMonth = date.getMonth() === visibleMonth.getMonth();

      if (!dayInMonth) {
        const blank = document.createElement("span");
        blank.className = "solasun-rental-calendar-day is-outside";
        blank.setAttribute("aria-hidden", "true");
        days.append(blank);
        continue;
      }

      const start = weekStart(date);
      const available = weekAvailability.get(start) === true;
      const selected = selectedWeeks.has(start);
      const button = document.createElement("button");

      button.type = "button";
      button.className = "solasun-rental-calendar-day";
      button.textContent = String(date.getDate());
      button.disabled = !available;
      button.setAttribute("aria-pressed", selected ? "true" : "false");
      button.setAttribute(
        "aria-label",
        `${dateLabel(date, { dateStyle: "full" })}: ${
          available ? config.strings.available : config.strings.unavailable
        }`,
      );

      if (!available) {
        button.classList.add("is-unavailable");
      } else if (selected) {
        button.classList.add("is-selected");
      } else {
        button.classList.add("is-available");
      }

      button.addEventListener("click", () => {
        if (selectedWeeks.has(start)) {
          selectedWeeks.delete(start);
        } else {
          selectedWeeks.add(start);
        }

        updateSelection();
        renderDays();
      });

      days.append(button);
    }

    monthLabel.textContent = dateLabel(visibleMonth, {
      month: "long",
      year: "numeric",
    });

    previousButton.disabled = monthKey(visibleMonth) <= monthKey(firstMonth);
    nextButton.disabled = monthKey(visibleMonth) >= monthKey(lastMonth);
  }

  function updateSelection() {
    const weeks = Array.from(selectedWeeks).sort();
    const currencyFormat = new Intl.NumberFormat(config.locale, {
      style: "currency",
      currency: config.currency,
    });
    const total = Number(config.weeklyRate) * weeks.length;

    totalLabel.textContent = currencyFormat.format(total);
    if (addButton) {
      addButton.disabled = weeks.length === 0;
    }

    if (weeks.length === 0) {
      selectionLabel.textContent = hasAvailableWeeks
        ? config.strings.selectWeeks
        : config.strings.noWeeks;
    } else {
      selectionLabel.textContent = `${config.strings.selectedWeeks}: ${weeks
        .map((week) => {
          const start = parseDate(week);
          const end = new Date(start);
          end.setDate(start.getDate() + 6);

          return `${dateLabel(start, {
            month: "short",
            day: "numeric",
          })} - ${dateLabel(end, { month: "short", day: "numeric" })}`;
        })
        .join(", ")} (${weeks.length} ${
        weeks.length === 1 ? "week" : "weeks"
      })`;
    }

    if (form) {
      form
        .querySelectorAll('input[name="solasun_rental_weeks[]"]')
        .forEach((input) => input.remove());

      weeks.forEach((week) => {
        const input = document.createElement("input");
        input.type = "hidden";
        input.name = "solasun_rental_weeks[]";
        input.value = week;
        form.append(input);
      });
    }
  }

  previousButton.addEventListener("click", () => {
    if (monthKey(visibleMonth) > monthKey(firstMonth)) {
      visibleMonth = new Date(
        visibleMonth.getFullYear(),
        visibleMonth.getMonth() - 1,
        1,
      );
      renderDays();
    }
  });

  nextButton.addEventListener("click", () => {
    if (monthKey(visibleMonth) < monthKey(lastMonth)) {
      visibleMonth = new Date(
        visibleMonth.getFullYear(),
        visibleMonth.getMonth() + 1,
        1,
      );
      renderDays();
    }
  });

  if (form) {
    form.addEventListener("submit", (event) => {
      if (selectedWeeks.size === 0) {
        event.preventDefault();
        selectionLabel.textContent = config.strings.selectWeeks;
      }
    });
  }

  renderWeekdays();
  renderDays();
  updateSelection();
})();
