<?php

namespace App\Actions\Alerts\Messages;

/**
 * The template every formatted transport uses until it picks one of its own. It can't be
 * edited, only duplicated. It covers every alert kind with one general version: device-keyed
 * alerts get the device details, links, maps and suppressed dependents; the rest fall back to
 * the alert's own one-line message.
 */
final class BuiltinTemplate
{
    public const NAME = 'Built-in default';

    /** @return array{versions: array<string, array<string, array<string, string>>>} */
    public static function content(): array
    {
        return ['versions' => ['general' => [
            'alert' => [
                'subject' => '⚠️ [{{ alert.label }}] {% if dependents_count > 0 %}[+{{ dependents_count }}] {% endif -%}{{ alert.subject }}{% if dependents_count > 0 %} - {{ dependents_count }} dependent {% if dependents_count == 1 %}device{% else %}devices{% endif %} suppressed{% endif -%}',
                'body' => self::ALERT_BODY,
                'short' => '{{ alert.label }} {{ alert.subject }}{% if device.site %} {{ device.site }}{% endif %} {{ alert.started_at | date: "%H:%M" }}{% if dependents_count > 0 %} +{{ dependents_count }} deps{% endif %}',
            ],
            'recovery' => [
                'subject' => '✅ [RESOLVED] {% if dependents_count > 0 %}[+{{ dependents_up }}/{{ dependents_count }}] {% endif -%}{{ alert.subject }}{% if alert.duration %}, {{ alert.duration }}{% endif %}{% if dependents_count > 0 %} - {{ dependents_up }} of {{ dependents_count }} dependents back up{% endif -%}',
                'body' => self::RECOVERY_BODY,
                'short' => 'RESOLVED {{ alert.subject }}{% if alert.duration %} after {{ alert.duration }}{% endif %}',
            ],
        ]]];
    }

    private const ALERT_BODY = <<<'LIQUID'
**{{ alert.message }}**

Since {{ alert.started_at | date: "%H:%M %Z, %-d %b" }}{% if alert.duration %} ({{ alert.duration }}){% endif %}.

{% if trunk -%}
| | This end | Far end |
| --- | --- | --- |
| Device | [{{ trunk.near.name }}]({{ trunk.near.url }}) | {% if trunk.far.url %}[{{ trunk.far.name }}]({{ trunk.far.url }}){% else %}{{ trunk.far.name | default: "unknown" }}{% endif %}{% if trunk.far.unit %}, {{ trunk.far.unit }}{% endif %}{% if trunk.far.down %} (down){% endif %} |
| Trunk | [{{ trunk.near.trunk }}]({{ trunk.near.trunk_url }}) | {% if trunk.far.trunk_url %}[{{ trunk.far.trunk }}]({{ trunk.far.trunk_url }}){% else %}{{ trunk.far.trunk | default: "unknown" }}{% endif %} |
{% if trunk.near.maps.size > 0 or trunk.far.maps.size > 0 -%}
| Maps | {% for m in trunk.near.maps %}[{{ m.name }}]({{ m.url }}){% unless forloop.last %}, {% endunless %}{% endfor %}{% if trunk.near.maps.size == 0 or trunk.near == nil %}none{% endif %} | {% for m in trunk.far.maps %}[{{ m.name }}]({{ m.url }}){% unless forloop.last %}, {% endunless %}{% endfor %}{% if trunk.far.maps.size == 0 or trunk.far == nil %}none{% endif %} |
{% endif %}

{% if trunk.links.size > 0 -%}
| Link | This end | Far end | State |
| --- | --- | --- | --- |
{% for l in trunk.links -%}
| {{ forloop.index }} | {{ l.from }} | {{ l.to | default: "unknown" }} | {% if l.down %}**Down**{% else %}Up{% endif %} |
{% endfor %}
{% endif -%}
{% endif -%}
{% if units -%}
| Unit | Role | State |
| --- | --- | --- |
{% for u in units.list -%}
| {{ u.name }} | {{ u.role | default: "none" | capitalize }} | {% if u.ok %}{{ u.state }}{% else %}**{{ u.state }}**{% endif %} |
{% endfor %}
{% if units.included.size > 0 -%}
Included here, not sent separately:

{% for i in units.included -%}
- [{{ i.name }}]({{ i.url }}) on {{ i.device }} {{ i.text }}
{% endfor %}
{% endif -%}
{% endif -%}
{% if device -%}
- Site: {{ device.site | default: "none" }}
{% if device.parent -%}
- Parent: {{ device.parent.name }} ({{ device.parent.ip }}), {{ device.parent.status }}
{% endif -%}
{% if device.agent -%}
- Agent: {{ device.agent }}
{% endif -%}
{% if device.last_rtt_ms -%}
- Last reply: {{ device.last_rtt_ms }} ms at {{ device.last_ping_at | date: "%H:%M" }}
{% endif -%}
{% if interface and trunk == nil -%}
- Interface: {{ interface.name }}
{% endif -%}
- Policy: {{ policy.name }}

{% unless trunk %}[{% if units %}Units{% else %}Open device{% endif %}]({% if units %}{{ units.url }}{% else %}{{ device.url }}{% endif %}) · {% endunless %}[Events]({{ device.events_url }}) · [Alerts]({{ links.alerts }})
{% if device.maps.size > 0 and trunk == nil %}
**On maps:** {% for m in device.maps %}[{{ m.name }}]({{ m.url }}){% unless forloop.last %}, {% endunless %}{% endfor %}
{% endif %}
{% else -%}
Policy: {{ policy.name }}

[Alerts]({{ links.alerts }})
{% endif %}

{% graph "latency" %}

{% graph "bandwidth" %}

{% if dependents_count > 0 %}
### {{ dependents_count }} dependent {% if dependents_count == 1 %}device{% else %}devices{% endif %} suppressed

{% for d in dependents limit: 25 -%}
- {{ d.name }} ({{ d.ip }}){% if d.down %} · down{% endif %}
{% endfor -%}
{% if dependents_count > 25 %}
And {{ dependents_count | minus: 25 }} more.
{% endif -%}
{% endif -%}
LIQUID;

    private const RECOVERY_BODY = <<<'LIQUID'
**{% if units %}Resolved: {{ units.summary }}{% else %}Resolved: {{ alert.message }}{% endif %}**

{% if units %}It was: {{ alert.message }}
{% endif %}
{% if alert.duration %}{% if alert.kind == "device_down" %}Down{% else %}From{% endif %} {{ alert.started_at | date: "%H:%M" }} to {{ alert.resolved_at | date: "%H:%M %Z" }} ({{ alert.duration }}).{% else %}Resolved at {{ alert.resolved_at | date: "%H:%M %Z" }}.{% endif %}

{% if trunk -%}
| | This end | Far end |
| --- | --- | --- |
| Device | [{{ trunk.near.name }}]({{ trunk.near.url }}) | {% if trunk.far.url %}[{{ trunk.far.name }}]({{ trunk.far.url }}){% else %}{{ trunk.far.name | default: "unknown" }}{% endif %}{% if trunk.far.unit %}, {{ trunk.far.unit }}{% endif %}{% if trunk.far.down %} (down){% endif %} |
| Trunk | [{{ trunk.near.trunk }}]({{ trunk.near.trunk_url }}) | {% if trunk.far.trunk_url %}[{{ trunk.far.trunk }}]({{ trunk.far.trunk_url }}){% else %}{{ trunk.far.trunk | default: "unknown" }}{% endif %} |
{% if trunk.near.maps.size > 0 or trunk.far.maps.size > 0 -%}
| Maps | {% for m in trunk.near.maps %}[{{ m.name }}]({{ m.url }}){% unless forloop.last %}, {% endunless %}{% endfor %}{% if trunk.near.maps.size == 0 or trunk.near == nil %}none{% endif %} | {% for m in trunk.far.maps %}[{{ m.name }}]({{ m.url }}){% unless forloop.last %}, {% endunless %}{% endfor %}{% if trunk.far.maps.size == 0 or trunk.far == nil %}none{% endif %} |
{% endif %}

{% if trunk.links.size > 0 -%}
| Link | This end | Far end | State |
| --- | --- | --- | --- |
{% for l in trunk.links -%}
| {{ forloop.index }} | {{ l.from }} | {{ l.to | default: "unknown" }} | {% if l.down %}**Down**{% else %}Up{% endif %} |
{% endfor %}
{% endif -%}
{% endif -%}
{% if units -%}
| Unit | Role | State |
| --- | --- | --- |
{% for u in units.list -%}
| {{ u.name }} | {{ u.role | default: "none" | capitalize }} | {% if u.ok %}{{ u.state }}{% else %}**{{ u.state }}**{% endif %} |
{% endfor %}
{% if units.included.size > 0 -%}
Included here, not sent separately:

{% for i in units.included -%}
- [{{ i.name }}]({{ i.url }}) on {{ i.device }} {{ i.text }}
{% endfor %}
{% endif -%}
{% endif -%}
{% if device -%}
- Site: {{ device.site | default: "none" }}
- Policy: {{ policy.name }}

{% unless trunk %}[{% if units %}Units{% else %}Open device{% endif %}]({% if units %}{{ units.url }}{% else %}{{ device.url }}{% endif %}) · {% endunless %}[Events]({{ device.events_url }}) · [Alerts]({{ links.alerts }})
{% else -%}
Policy: {{ policy.name }}

[Alerts]({{ links.alerts }})
{% endif %}

{% graph "latency" %}

{% graph "bandwidth" %}

{% if dependents_count > 0 %}
### {{ dependents_up }} of {{ dependents_count }} dependents back up
{% for d in dependents -%}
{% if d.down %}
- Still down: {{ d.name }} ({{ d.ip }})
{%- endif %}
{%- endfor %}
{% endif -%}
LIQUID;
}
