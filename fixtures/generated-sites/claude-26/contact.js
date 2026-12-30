// Preselect the trip from the link, and open the visitor's email app with the message filled in.
var form = document.getElementById('ask');
var trip = document.getElementById('trip');
var wanted = new URLSearchParams(location.search).get('trip');
if (wanted) {
  for (var i = 0; i < trip.options.length; i++) if (trip.options[i].value === wanted) trip.selectedIndex = i;
}
form.addEventListener('submit', function (e) {
  e.preventDefault();
  var name = document.getElementById('name').value;
  var label = trip.options[trip.selectedIndex].text;
  var body = document.getElementById('msg').value + '\n\n' + name + '\n' + document.getElementById('email').value;
  location.href = 'mailto:hello@example.com?subject=' + encodeURIComponent('Trip: ' + label) + '&body=' + encodeURIComponent(body);
});
