<?php

namespace App\Actions\Alerts\Messages;

/**
 * The template every formatted transport uses until it picks one of its own. It can't be
 * edited, only duplicated. A device going down has a version of its own, which says what is known
 * about the outage and groups its links; every other kind shares the general one, where
 * device-keyed alerts get the device details, links and maps, and the rest fall back to the
 * alert's own one-line message.
 */
final class BuiltinTemplate
{
    public const NAME = 'Built-in default';

    /** @return array{versions: array<string, array<string, array<string, string>>>} */
    public static function content(): array
    {
        return ['versions' => ['general' => self::general(), 'device_down' => self::deviceDown()]];
    }

    /** @return array<string, array<string, string>> */
    private static function general(): array
    {
        return [
            'alert' => [
                'subject' => '{{ alert.emoji }} [{{ alert.label }}] {% if dependents_count > 0 %}[+{{ dependents_count }}] {% endif -%}{{ alert.subject }}{% if dependents_count > 0 %} - {{ dependents_count }} dependent {% if dependents_count == 1 %}device{% else %}devices{% endif %} suppressed{% endif -%}',
                'body' => self::ALERT_BODY,
                'short' => '{{ alert.label }} {{ alert.subject }}{% if device.site %} {{ device.site }}{% endif %} {{ alert.started_at | date: "%H:%M" }}{% if dependents_count > 0 %} +{{ dependents_count }} deps{% endif %}',
            ],
            'recovery' => [
                'subject' => '{{ alert.emoji }} [{{ alert.label }}] {% if dependents_count > 0 %}[+{{ dependents_up }}/{{ dependents_count }}] {% endif -%}{{ alert.subject }}{% if alert.duration %}, {{ alert.duration }}{% endif %}{% if dependents_count > 0 %} - {{ dependents_up }} of {{ dependents_count }} dependents back up{% endif -%}',
                'body' => self::RECOVERY_BODY,
                'short' => '{{ alert.state }} {% if alert.kind != "device_down" %}{{ alert.label_short }} {% endif %}{{ alert.subject }}{% if alert.duration %} after {{ alert.duration }}{% endif %}',
            ],
        ];
    }

    /** @return array<string, array<string, string>> */
    private static function deviceDown(): array
    {
        $general = self::general();

        return [
            'alert' => ['body' => self::DOWN_BODY] + $general['alert'],
            'recovery' => [
                'subject' => '{{ alert.emoji }} [{{ alert.label }}] {% if dependents_count > 0 and group == nil %}[+{{ dependents_up }}/{{ dependents_count }}] {% endif -%}{{ alert.subject }}{% if alert.duration %}, {{ alert.duration }}{% endif %}{% if group %} - {% if group.down == 0 %}all {{ group.total }}{% else %}{{ group.up }} of {{ group.total }}{% endif %} dependents back up{% elsif dependents_count > 0 %} - {{ dependents_up }} of {{ dependents_count }} dependents back up{% endif -%}',
                'body' => self::UP_BODY,
                'short' => '{{ alert.state }} {{ alert.subject }}{% if alert.duration %} after {{ alert.duration }}{% endif %}{% if alert.restarted %}, restarted{% elsif alert.restarted == false %}, no restart{% endif %}',
            ],
        ];
    }

    private const ALERT_BODY = <<<'LIQUID'
**{{ alert.message }}**

Since {{ alert.started_at | date: "%H:%M %Z, %-d %b" }}{% if alert.duration %} ({{ alert.duration }}){% endif %}.

{% if device -%}
- Site: {% if device.site_url %}[{{ device.site }}]({{ device.site_url }}) ([Open site Smokeshow]({{ device.site_smokeshow_url }})){% else %}none{% endif %}
{% if device.parent -%}
- Parent: [{{ device.parent.name }} ({{ device.parent.ip }})]({{ device.parent.url }}), {{ device.parent.status }}
{% endif -%}
{% if device.agent -%}
- Agent: {{ device.agent }}
{% endif -%}
{% if device.last_rtt_ms -%}
- Last reply: {{ device.last_rtt_ms }} ms at {{ device.last_ping_at | date: "%H:%M" }}
{% endif -%}
{% if interface -%}
- Interface: {{ interface.name }}
{% endif -%}
- Alert Policy: {{ policy.name }}

[Open device]({{ device.url }}) · [Events]({{ device.events_url }})
{% if device.maps.size > 0 %}
**On maps:**

{% for m in device.maps -%}
- [{{ m.name }}]({{ m.url }}) ([Availability]({{ m.availability_url }}), [Smokeshow]({{ m.smokeshow_url }}))
{% endfor %}
{% endif %}
{% else -%}
Alert Policy: {{ policy.name }}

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
{% if alert.follow_up -%}
**{{ dependents_up }} more {% if dependents_up == 1 %}device{% else %}devices{% endif %} behind {{ device.name }} {% if dependents_up == 1 %}is{% else %}are{% endif %} back.**
{% elsif alert.update -%}
**{{ device.name }} is back. {{ dependents_down }} of the {{ dependents_count }} devices behind it {% if dependents_down == 1 %}is{% else %}are{% endif %} still down.**
{% else -%}
**{{ alert.resolved_message }}**

The original alert was: {{ alert.message }}
{% endif %}

{% if alert.duration %}{% if alert.kind == "device_down" %}Down{% else %}From{% endif %} {{ alert.started_at | date: "%H:%M" }} to {{ alert.resolved_at | date: "%H:%M %Z" }} ({{ alert.duration }}).{% else %}Resolved at {{ alert.resolved_at | date: "%H:%M %Z" }}.{% endif %}

{% if device -%}
- Site: {% if device.site_url %}[{{ device.site }}]({{ device.site_url }}) ([Open site Smokeshow]({{ device.site_smokeshow_url }})){% else %}none{% endif %}
- Alert Policy: {{ policy.name }}

[Open device]({{ device.url }}) · [Events]({{ device.events_url }})
{% if device.maps.size > 0 %}
**On maps:**

{% for m in device.maps -%}
- [{{ m.name }}]({{ m.url }}) ([Availability]({{ m.availability_url }}), [Smokeshow]({{ m.smokeshow_url }}))
{% endfor %}
{% endif %}
{% else -%}
Alert Policy: {{ policy.name }}

[Alerts]({{ links.alerts }})
{% endif %}

{% unless alert.follow_up %}
{% graph "latency" %}

{% graph "bandwidth" %}
{% endunless %}

{% if dependents_count > 0 %}
### {{ dependents_up }} of {{ dependents_count }} dependents back up
{% if alert.follow_up -%}
{% for d in dependents -%}
{% unless d.down %}
- Back: {{ d.name }} ({{ d.ip }})
{%- endunless %}
{%- endfor %}
{%- endif %}
{%- for d in dependents -%}
{% if d.down %}
- Still down: {{ d.name }} ({{ d.ip }}){% if d.separate %}, alerting separately{% endif %}
{%- endif %}
{%- endfor %}
{% endif -%}
LIQUID;

    private const DOWN_BODY = <<<'LIQUID'
**{{ alert.message }}**

{% if alert.original -%}
- The original alert was: {{ alert.original }}
{% endif %}
{% if known.size > 0 %}
### What we know

{% for f in known -%}
- {% if f.strong %}**{{ f.strong }}** {% endif %}{% if f.cause %}***{{ f.cause }}*** {% endif %}{{ f.text }}
{% endfor %}
{% endif %}

{% if parent -%}
* Parent: [{{ parent.name }} ({{ parent.ip }})]({{ parent.url }}), {{ parent.status }}
{% endif -%}
{% if group == nil and device.agent -%}
* Agent: {{ device.agent }}
{% endif -%}
* Alert Policy: {{ policy.name }}

{% if group %}
### {{ group.down }} of {{ group.total }} dependents still down

{% for d in group.list -%}
{% if d.down -%}
- Still down: {{ d.name }} ({{ d.ip }}){% if parent == nil and d.parent %}, behind {{ d.parent }}{% endif %}
{% endif -%}
{% endfor -%}
{% for d in group.list -%}
{% unless d.down -%}
- Back: {{ d.name }} ({{ d.ip }}) (uptime: {{ d.uptime }})
{% endunless -%}
{% endfor %}
{% endif %}
**Device Links**

{% for d in devices limit: 25 -%}
{% if devices.size > 1 or group -%}
- [{{ d.name }} ({{ d.ip }})]({{ d.url }})
  - [Overview]({{ d.url }}) · [Events]({{ d.events_url }}) · [Graphs]({{ d.graphs_url }}) · [Neighbors]({{ d.neighbors_url }}) · [Smokeshow]({{ d.smokeshow_url }}) · [Topology]({{ d.topology_url }})
{% else -%}
- [Overview]({{ d.url }}) · [Events]({{ d.events_url }}) · [Graphs]({{ d.graphs_url }}) · [Neighbors]({{ d.neighbors_url }}) · [Smokeshow]({{ d.smokeshow_url }}) · [Topology]({{ d.topology_url }})
{% endif -%}
{% endfor %}
{% if maps.size > 0 %}
**Map Links**

{% for m in maps -%}
- [{{ m.name }}]({{ m.url }})
  - [Availability]({{ m.availability_url }}), [Outages]({{ m.outages_url }}), [Smokeshow]({{ m.smokeshow_url }}), [Topology]({{ m.topology_url }})
{% endfor %}
{% endif %}
{% if sites.size > 0 %}
**Site Links**

{% for s in sites -%}
- [{{ s.name }}]({{ s.url }})
  - [Availability]({{ s.availability_url }}), [Outages]({{ s.outages_url }}), [Smokeshow]({{ s.smokeshow_url }}), [Topology]({{ s.topology_url }})
{% endfor %}
{% endif %}

{% unless group %}
{% graph "latency" %}

{% graph "bandwidth" %}
{% endunless %}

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

    private const UP_BODY = <<<'LIQUID'
{% if group -%}
**{{ alert.resolved_message }}**
{% elsif alert.follow_up -%}
**{{ dependents_up }} more {% if dependents_up == 1 %}device{% else %}devices{% endif %} behind {{ device.name }} {% if dependents_up == 1 %}is{% else %}are{% endif %} back.**
{% elsif alert.update -%}
**{{ device.name }} is back. {{ dependents_down }} of the {{ dependents_count }} devices behind it {% if dependents_down == 1 %}is{% else %}are{% endif %} still down.**
{% else -%}
**{{ alert.resolved_message }}**
{% endif %}

- The original alert was: {{ alert.original }}

{% if known.size > 0 %}
### What we know

{% for f in known -%}
- {% if f.strong %}**{{ f.strong }}** {% endif %}{% if f.cause %}***{{ f.cause }}*** {% endif %}{{ f.text }}
{% endfor %}
{% endif %}

{% if parent -%}
* Parent: [{{ parent.name }} ({{ parent.ip }})]({{ parent.url }}), {{ parent.status }}
{% endif -%}
{% if group == nil and device.agent -%}
* Agent: {{ device.agent }}
{% endif -%}
* Alert Policy: {{ policy.name }}

{% if group %}
{% if dependents_count > 0 %}
### {{ dependents_up }} of {{ dependents_count }} dependents back up

{% for d in dependents -%}
{% unless d.down -%}
- Back: {{ d.name }} ({{ d.ip }}){% if d.uptime %} (uptime: {{ d.uptime }}){% endif %}
{% endunless -%}
{% endfor -%}
{% for d in dependents -%}
{% if d.down -%}
- Still down: {{ d.name }} ({{ d.ip }}){% if d.separate %}, alerting separately{% endif %}
{% endif -%}
{% endfor %}
{% endif %}
{% endif %}

**Device Links**

{% for d in devices limit: 25 -%}
{% if devices.size > 1 or group -%}
- [{{ d.name }} ({{ d.ip }})]({{ d.url }})
  - [Overview]({{ d.url }}) · [Events]({{ d.events_url }}) · [Graphs]({{ d.graphs_url }}) · [Neighbors]({{ d.neighbors_url }}) · [Smokeshow]({{ d.smokeshow_url }}) · [Topology]({{ d.topology_url }})
{% else -%}
- [Overview]({{ d.url }}) · [Events]({{ d.events_url }}) · [Graphs]({{ d.graphs_url }}) · [Neighbors]({{ d.neighbors_url }}) · [Smokeshow]({{ d.smokeshow_url }}) · [Topology]({{ d.topology_url }})
{% endif -%}
{% endfor %}
{% if maps.size > 0 %}
**Map Links**

{% for m in maps -%}
- [{{ m.name }}]({{ m.url }})
  - [Availability]({{ m.availability_url }}), [Outages]({{ m.outages_url }}), [Smokeshow]({{ m.smokeshow_url }}), [Topology]({{ m.topology_url }})
{% endfor %}
{% endif %}
{% if sites.size > 0 %}
**Site Links**

{% for s in sites -%}
- [{{ s.name }}]({{ s.url }})
  - [Availability]({{ s.availability_url }}), [Outages]({{ s.outages_url }}), [Smokeshow]({{ s.smokeshow_url }}), [Topology]({{ s.topology_url }})
{% endfor %}
{% endif %}

{% unless alert.follow_up or group %}
{% graph "latency" %}

{% graph "bandwidth" %}
{% endunless %}

{% unless group %}
{% if dependents_count > 0 %}
### {{ dependents_up }} of {{ dependents_count }} dependents back up

{% for d in dependents -%}
{% unless d.down -%}
- Back: {{ d.name }} ({{ d.ip }}){% if d.uptime %} (uptime: {{ d.uptime }}){% endif %}
{% endunless -%}
{% endfor -%}
{% for d in dependents -%}
{% if d.down -%}
- Still down: {{ d.name }} ({{ d.ip }}){% if d.separate %}, alerting separately{% endif %}
{% endif -%}
{% endfor %}
{% endif %}
{% endunless %}
LIQUID;
}
