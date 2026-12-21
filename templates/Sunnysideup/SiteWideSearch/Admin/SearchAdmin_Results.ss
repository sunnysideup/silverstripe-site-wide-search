<% if $SearchResults %>
<ul class="search-results-for-site-wide-search">
    <% loop $SearchResults %>
    <li>
        <% if $CMSThumbnail %>
        $CMSThumbnail
        <% else %>
        <span class="search-result-type">$SingularName</span>
        <% end_if %>
        <% if $HasCMSEditLink %>
        <a href="$CMSEditLink" class="edit-from-quick-search" target="_parent">✎</a>
        <% else %>
        <span class="no-edit-from-quick-search" title="This record cannot be edited in the CMS">N/A</span>
        <% end_if %>
        <a <% if $HasLink %> href="$Link"<% else %> class="disabled"<% end_if %> target="_blank">$Title</a>
    </li>
    <% end_loop %>
</ul>
<% else %>
    <p class="message warning">
        No results where found!
    </p>
<% end_if %>
