(function () {
  var box = document.querySelector('[data-calc=estimate]'); if (!box) return;
  var num = function (n) { return Math.round(n).toLocaleString('en-IN').replace(/\d/g, function (d) { return '০১২৩৪৫৬৭৮৯'[d]; }); };
  var area = box.querySelector('[data-i=area]');
  var run = function () {
    var sum = 0;
    box.querySelectorAll('tr[data-q]').forEach(function (row) {
      var amount = area.value * row.dataset.q, cost = amount * row.dataset.r, cells = row.querySelectorAll('td');
      cells[0].textContent = num(amount) + ' ' + row.dataset.u; cells[1].textContent = num(cost); sum += cost;
    });
    box.querySelector('[data-o=area]').textContent = num(area.value) + ' sft';
    box.querySelector('[data-o=sum]').textContent = '৳ ' + num(sum);
  };
  area.addEventListener('input', run); run();
})();
