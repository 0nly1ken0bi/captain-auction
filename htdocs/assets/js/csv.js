/* CSV reading and writing. Handles quoted fields with commas, quotes and line breaks
   (Google Forms exports put line breaks inside header cells). */
(function () {
  'use strict';

  function detectDelimiter(text) {
    var firstLine = '';
    var inQuotes = false;
    for (var i = 0; i < text.length && i < 20000; i++) {
      var ch = text[i];
      if (ch === '"') inQuotes = !inQuotes;
      else if (!inQuotes && (ch === '\n' || ch === '\r')) break;
      firstLine += ch;
    }
    var best = ',';
    var bestCount = -1;
    [',', ';', '\t'].forEach(function (d) {
      var count = firstLine.split(d).length - 1;
      if (count > bestCount) { best = d; bestCount = count; }
    });
    return best;
  }

  /** Returns rows as arrays of strings. Blank rows are dropped. */
  function parse(text) {
    text = String(text || '').replace(/^\uFEFF/, '');
    var delimiter = detectDelimiter(text);
    var rows = [];
    var row = [];
    var field = '';
    var inQuotes = false;
    for (var i = 0; i < text.length; i++) {
      var ch = text[i];
      if (inQuotes) {
        if (ch === '"') {
          if (text[i + 1] === '"') { field += '"'; i++; } else inQuotes = false;
        } else field += ch;
      } else if (ch === '"' && field === '') {
        inQuotes = true;
      } else if (ch === delimiter) {
        row.push(field); field = '';
      } else if (ch === '\n' || ch === '\r') {
        if (ch === '\r' && text[i + 1] === '\n') i++;
        row.push(field); field = '';
        rows.push(row); row = [];
      } else field += ch;
    }
    if (field !== '' || row.length) { row.push(field); rows.push(row); }
    return rows.filter(function (r) { return r.some(function (cell) { return cell.trim() !== ''; }); });
  }

  /** Short column label: the first line of a (possibly multi-line) header cell. */
  function label(header, index) {
    var first = String(header || '').split(/\r?\n/).map(function (s) { return s.trim(); }).filter(Boolean)[0] || '';
    first = first.replace(/\s+/g, ' ');
    if (first.length > 80) first = first.slice(0, 77) + '...';
    return first || 'Column ' + (index + 1);
  }

  /** Escape one cell for a CSV file. Cells that a spreadsheet would run as a formula get a leading quote. */
  function cell(value) {
    var text = value === null || value === undefined ? '' : String(value);
    if (/^[=+\-@\t\r]/.test(text)) text = "'" + text;
    if (/[",\r\n]/.test(text)) text = '"' + text.replace(/"/g, '""') + '"';
    return text;
  }

  function stringify(rows) {
    return '\uFEFF' + rows.map(function (r) { return r.map(cell).join(','); }).join('\r\n') + '\r\n';
  }

  window.CSV = { parse: parse, label: label, stringify: stringify };
})();
