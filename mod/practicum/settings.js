// Moodle plugin, GPL v3 or later.
/* global M */
M.mod_practicum = M.mod_practicum || {};

/** Preview the expanded count. The server validates the submitted selection independently. */
M.mod_practicum.initSettings = function(Y, groups, limit, totalLabel, maxLabel) {
    const output = document.getElementById('practicum-total');
    const form = output.closest('form');
    const field = name => form.elements.namedItem(name);
    const count = input => Math.max(0, Number.parseInt(input.value, 10) || 0);
    const selected = name => Array.from(form.querySelectorAll('select[name="' + name + '[]"] option:checked'),
        option => option.value).filter(Boolean);
    const update = () => {
        const mode = field('selectionmode').value;
        let total = 0;
        let maximum = null;
        if (field('learningtopic').value) {
            total = 2 * count(field('topiccount'));
            maximum = 50;
        } else if (mode === 'advanced') {
            form.querySelectorAll('input[name^="blockcount["]').forEach(input => {
                total += count(input) * selected(input.name.replace('blockcount', 'blocktype')).length;
            });
        } else {
            const all = form.querySelector('input[type=checkbox][name="selectalltypes"]').checked;
            const types = new Set(all ? [] : selected('selectedtypes'));
            Object.entries(groups).forEach(([group, ids]) => {
                if (all || form.querySelector('input[type=checkbox][name="selectedgroups[' + group + ']"]').checked) {
                    ids.forEach(id => types.add(id));
                }
            });
            total = mode === 'once' ? types.size : count(field('sharedcount')) * (mode === 'each' ? types.size : 1);
            if (mode === 'each' && types.size) {
                maximum = Math.floor(limit / types.size);
            }
        }
        const cap = field('learningtopic').value ? 2 * maximum : limit;
        output.textContent = totalLabel + ': ' + total + ' / ' + cap +
            (maximum === null ? '' : '. ' + maxLabel + ': ' + maximum);
        output.classList.toggle('text-danger', total > cap);
    };
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    update();
};
