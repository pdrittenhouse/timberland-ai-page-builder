// Expose the actual settled state for project styling; Bootstrap remains the toggle implementation.
for (const [eventName, state] of [['shown.bs.collapse', 'expanded'], ['hidden.bs.collapse', 'collapsed']]) {
  document.addEventListener(eventName, (event) => {
    const notice = event.target.closest('.design-notice');
    if (notice) notice.dataset.detailsState = state;
  });
}
