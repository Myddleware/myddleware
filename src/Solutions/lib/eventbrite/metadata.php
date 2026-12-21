<?php
/*********************************************************************************
 * This file is part of Myddleware.

 * @package Myddleware
 * @copyright Copyright (C) 2013 - 2015  Stéphane Faure - CRMconsult EURL
 * @copyright Copyright (C) 2015 - 2016  Stéphane Faure - Myddleware ltd - contact@myddleware.com
 * @link http://www.myddleware.com

 This file is part of Myddleware.

 Myddleware is free software: you can redistribute it and/or modify
 it under the terms of the GNU General Public License as published by
 the Free Software Foundation, either version 3 of the License, or
 (at your option) any later version.

 Myddleware is distributed in the hope that it will be useful,
 but WITHOUT ANY WARRANTY; without even the implied warranty of
 MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 GNU General Public License for more details.

 You should have received a copy of the GNU General Public License
 along with Myddleware.  If not, see <http://www.gnu.org/licenses/>.
*********************************************************************************/

/*
 * Eventbrite modules
 *  - label : module label
 *  - source / target : the module can be read / written
 *  - refField : field (of $moduleFields) used as reference date to read the module
 *  - list : call used to read the module
 *      - endpoint : {organization_id} is replaced by the organization of the connector
 *      - key : key of the records in the response
 *      - query : parameters added to the call (e.g. page_size, not accepted by every endpoint)
 *      - changedSinceParam : parameter used to filter the records changed after the reference date (if the API allows it).
 *        Without this parameter, all the records returned by the call are read and filtered with the field refField.
 *      - byEvent : the endpoint ({event_id}) is called for each event not ended or ended for less than N days
 *        (rule param eventEndedDays, default : 30)
 *  - idFields : fields of the Eventbrite record used to build the Myddleware id, separated by |, default : ['id'].
 *    Used when the API needs several ids to read one record (e.g. attendee : <event_id>|<id>).
 *  - get : call used to read one record, each {<idField>} is replaced by the corresponding part of the record id
 *  - create / update : calls used to create / update a record ({id} is replaced by the target id)
 *  - wrapper : key of the record in the body of the create / update calls
 */
$moduleConfig = [
    'events' => [
        'label' => 'Events',
        'source' => true,
        'target' => true,
        'refField' => 'changed',
        'list' => [
            'endpoint' => 'organizations/{organization_id}/events/',
            'key' => 'events',
            // Only the current and future events are read. A past event can be read by id.
            'query' => ['time_filter' => 'current_future', 'status' => 'all', 'page_size' => 50],
        ],
        'get' => 'events/{id}/',
        'create' => 'organizations/{organization_id}/events/',
        'update' => 'events/{id}/',
        'wrapper' => 'event',
    ],
    // Attendees of all the events of the organization (one attendee per ticket) : registered, checked in, cancelled, refunded...
    'attendees' => [
        'label' => 'Attendees',
        'source' => true,
        'target' => false,
        'refField' => 'changed',
        'list' => [
            // The endpoint of the organization ignores changed_since (all the attendees are returned) : the attendees are read event by event
            'endpoint' => 'events/{event_id}/attendees/',
            'key' => 'attendees',
            // Eventbrite returns the attendees changed on or after this date
            'changedSinceParam' => 'changed_since',
            // Read for each event not ended or ended for less than N days (rule param eventEndedDays)
            'byEvent' => true,
        ],
        // The event id is required to read an attendee
        'idFields' => ['event_id', 'id'],
        'get' => 'events/{event_id}/attendees/{id}/',
    ],
];

/*
 * Fields of each module (Myddleware format) with these additional keys, removed before being returned to Myddleware :
 *  - path : path of the field in the Eventbrite record (e.g. start.utc), default : the field name
 *  - writePath : path of the field in the body of the create / update calls, default : path
 *  - format : conversion of the value
 *      - bool : true / false in Eventbrite, 1 / 0 in Myddleware
 *      - int : integer
 *      - datetime : UTC date, Y-m-d\TH:i:s\Z in Eventbrite, Y-m-d H:i:s in Myddleware
 *      - html : plain text in Myddleware converted into HTML (special characters encoded)
 *  - readOnly : the field can't be sent to Eventbrite
 *  - createOnly : the field is sent only for a creation
 *  - requiredWith : fields that have to be sent with this field
 *  - required : (target only) the field is required to create a record
 */
$moduleFields = [
    'events' => [
        'name' => ['label' => 'Name', 'required' => 1, 'path' => 'name.text', 'writePath' => 'name.html', 'format' => 'html'],
        'summary' => ['label' => 'Summary (140 characters max, exclusive with description)'],
        'description' => ['label' => 'Description (HTML, deprecated by Eventbrite)', 'type' => 'text', 'type_bdd' => 'text', 'path' => 'description.html'],
        'url' => ['label' => 'URL', 'readOnly' => true],
        'start_timezone' => ['label' => 'Start timezone (e.g. Europe/Paris)', 'required' => 1, 'path' => 'start.timezone', 'requiredWith' => ['start_utc']],
        'start_utc' => ['label' => 'Start date (UTC)', 'required' => 1, 'path' => 'start.utc', 'format' => 'datetime', 'requiredWith' => ['start_timezone']],
        'start_local' => ['label' => 'Start date (local)', 'path' => 'start.local', 'readOnly' => true],
        'end_timezone' => ['label' => 'End timezone (e.g. Europe/Paris)', 'required' => 1, 'path' => 'end.timezone', 'requiredWith' => ['end_utc']],
        'end_utc' => ['label' => 'End date (UTC)', 'required' => 1, 'path' => 'end.utc', 'format' => 'datetime', 'requiredWith' => ['end_timezone']],
        'end_local' => ['label' => 'End date (local)', 'path' => 'end.local', 'readOnly' => true],
        'currency' => ['label' => 'Currency (ISO 4217, e.g. EUR)', 'required' => 1],
        'status' => ['label' => 'Status', 'readOnly' => true],
        'created' => ['label' => 'Created', 'readOnly' => true],
        'changed' => ['label' => 'Changed', 'readOnly' => true],
        'published' => ['label' => 'Published', 'readOnly' => true],
        'online_event' => ['label' => 'Online event (1 / 0)', 'format' => 'bool'],
        'hide_start_date' => ['label' => 'Hide start date (1 / 0)', 'format' => 'bool'],
        'hide_end_date' => ['label' => 'Hide end date (1 / 0)', 'format' => 'bool'],
        'listed' => ['label' => 'Listed (1 / 0)', 'format' => 'bool'],
        'shareable' => ['label' => 'Shareable (1 / 0)', 'format' => 'bool'],
        'invite_only' => ['label' => 'Invite only (1 / 0)', 'format' => 'bool'],
        'show_remaining' => ['label' => 'Show remaining tickets (1 / 0)', 'format' => 'bool'],
        'password' => ['label' => 'Password'],
        'capacity' => ['label' => 'Capacity', 'format' => 'int'],
        'is_reserved_seating' => ['label' => 'Reserved seating (1 / 0)', 'format' => 'bool'],
        'is_series' => ['label' => 'Series parent (1 / 0)', 'format' => 'bool'],
        'organizer_id' => ['label' => 'Organizer ID'],
        'venue_id' => ['label' => 'Venue ID'],
        'format_id' => ['label' => 'Format ID'],
        'category_id' => ['label' => 'Category ID'],
        'subcategory_id' => ['label' => 'Subcategory ID'],
        'logo_id' => ['label' => 'Logo ID'],
        'source' => ['label' => 'Source'],
        'locale' => ['label' => 'Locale (e.g. fr_FR, creation only)', 'createOnly' => true],
    ],
    'attendees' => [
        'attendee_id' => ['label' => 'Attendee ID', 'path' => 'id'],
        'event_id' => ['label' => 'Event ID', 'relate' => 1],
        'order_id' => ['label' => 'Order ID'],
        'status' => ['label' => 'Status (Attending, Checked In, Not Attending, Deleted...)'],
        'checked_in' => ['label' => 'Checked in (1 / 0)'],
        'cancelled' => ['label' => 'Cancelled (1 / 0)'],
        'refunded' => ['label' => 'Refunded (1 / 0)'],
        'created' => ['label' => 'Created (registration date)'],
        'changed' => ['label' => 'Changed'],
        'ticket_class_id' => ['label' => 'Ticket class ID'],
        'ticket_class_name' => ['label' => 'Ticket class name'],
        'name' => ['label' => 'Name', 'path' => 'profile.name'],
        'first_name' => ['label' => 'First name', 'path' => 'profile.first_name'],
        'last_name' => ['label' => 'Last name', 'path' => 'profile.last_name'],
        'email' => ['label' => 'Email', 'path' => 'profile.email'],
        'cell_phone' => ['label' => 'Cell phone', 'path' => 'profile.cell_phone'],
        'company' => ['label' => 'Company', 'path' => 'profile.company'],
        'job_title' => ['label' => 'Job title', 'path' => 'profile.job_title'],
        // Billing address (filled only if the billing address is collected in the order form of the event)
        'bill_address_1' => ['label' => 'Billing address line 1', 'path' => 'profile.addresses.bill.address_1'],
        'bill_address_2' => ['label' => 'Billing address line 2', 'path' => 'profile.addresses.bill.address_2'],
        'bill_city' => ['label' => 'Billing city', 'path' => 'profile.addresses.bill.city'],
        'bill_region' => ['label' => 'Billing region', 'path' => 'profile.addresses.bill.region'],
        'bill_postal_code' => ['label' => 'Billing postal code', 'path' => 'profile.addresses.bill.postal_code'],
        'bill_country' => ['label' => 'Billing country (ISO 3166 code)', 'path' => 'profile.addresses.bill.country'],
        // Home address (filled only if collected in the order form of the event)
        'home_address_1' => ['label' => 'Home address line 1', 'path' => 'profile.addresses.home.address_1'],
        'home_address_2' => ['label' => 'Home address line 2', 'path' => 'profile.addresses.home.address_2'],
        'home_city' => ['label' => 'Home city', 'path' => 'profile.addresses.home.city'],
        'home_region' => ['label' => 'Home region', 'path' => 'profile.addresses.home.region'],
        'home_postal_code' => ['label' => 'Home postal code', 'path' => 'profile.addresses.home.postal_code'],
        'home_country' => ['label' => 'Home country (ISO 3166 code)', 'path' => 'profile.addresses.home.country'],
        // Work address (filled only if collected in the order form of the event)
        'work_address_1' => ['label' => 'Work address line 1', 'path' => 'profile.addresses.work.address_1'],
        'work_address_2' => ['label' => 'Work address line 2', 'path' => 'profile.addresses.work.address_2'],
        'work_city' => ['label' => 'Work city', 'path' => 'profile.addresses.work.city'],
        'work_region' => ['label' => 'Work region', 'path' => 'profile.addresses.work.region'],
        'work_postal_code' => ['label' => 'Work postal code', 'path' => 'profile.addresses.work.postal_code'],
        'work_country' => ['label' => 'Work country (ISO 3166 code)', 'path' => 'profile.addresses.work.country'],
        // Shipping address (filled only if collected in the order form of the event)
        'ship_address_1' => ['label' => 'Shipping address line 1', 'path' => 'profile.addresses.ship.address_1'],
        'ship_address_2' => ['label' => 'Shipping address line 2', 'path' => 'profile.addresses.ship.address_2'],
        'ship_city' => ['label' => 'Shipping city', 'path' => 'profile.addresses.ship.city'],
        'ship_region' => ['label' => 'Shipping region', 'path' => 'profile.addresses.ship.region'],
        'ship_postal_code' => ['label' => 'Shipping postal code', 'path' => 'profile.addresses.ship.postal_code'],
        'ship_country' => ['label' => 'Shipping country (ISO 3166 code)', 'path' => 'profile.addresses.ship.country'],
        'barcode_status' => ['label' => 'Barcode status (unused, used, refunded)', 'path' => 'barcodes.0.status'],
        'gross' => ['label' => 'Total cost', 'path' => 'costs.gross.major_value'],
        'currency' => ['label' => 'Currency', 'path' => 'costs.gross.currency'],
        'delivery_method' => ['label' => 'Delivery method'],
        'guestlist_id' => ['label' => 'Guest list ID'],
        'invited_by' => ['label' => 'Invited by'],
        // Answers to the custom questions (JSON)
        'answers' => ['label' => 'Answers to the custom questions (JSON)', 'type' => 'text', 'type_bdd' => 'text'],
    ],
];
