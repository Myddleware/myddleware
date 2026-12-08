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

namespace App\Solutions;

use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;

/**
 * Eventbrite connector (source and target).
 * API : https://www.eventbrite.com/platform/api
 * Authentication : private token (https://www.eventbrite.com/platform/api-keys)
 *
 * The modules and their fields are described in lib/eventbrite/metadata.php :
 * add a module there to read / write it with the generic methods of this class.
 *
 * Read : if the API can filter the records by modification date (list.changedSinceParam), the filter is used.
 * Otherwise all the records returned by the list call are read and filtered with the reference field
 * (e.g. events : current and future events, a past event can be read by id).
 * Attendees are read event by event (the organization endpoint ignores changed_since), only for the events
 * not ended or ended for less than N days (rule param eventEndedDays).
 * The records aren't published by Myddleware.
 */
class eventbrite extends solution
{
    protected string $apiUrl = 'https://www.eventbriteapi.com/v3';
    protected string $organizationId = '';

    // Keys of the metadata fields that aren't Myddleware keys
    protected array $metadataKeys = ['path', 'writePath', 'format', 'readOnly', 'createOnly', 'requiredWith'];

    // Default value of the rule param eventEndedDays
    public const DEFAULT_EVENT_ENDED_DAYS = 30;

    // Pages and records read by the last read call (performance log)
    protected array $readStats = ['pages' => 0, 'records' => 0];

    // Loaded from lib/eventbrite/metadata.php
    protected array $moduleConfig = [];
    protected array $moduleFieldsMetadata = [];

    public function getFieldsLogin(): array
    {
        return [
            [
                'name' => 'token',
                'type' => PasswordType::class,
                'label' => 'solution.fields.token',
            ],
            [
                // Optional : the first organization of the user is used if empty
                'name' => 'organizationid',
                'type' => TextType::class,
                'label' => 'solution.fields.organizationid',
            ],
        ];
    }

    // Check the token and get the organization
    public function login($paramConnexion)
    {
        parent::login($paramConnexion);
        try {
            $this->setMetadata();
            $organizations = $this->eventbriteCall('GET', 'users/me/organizations/');
            if (empty($organizations['organizations'])) {
                throw new \Exception('No organization found for this Eventbrite token.');
            }
            if (!empty($this->paramConnexion['organizationid'])) {
                $organizationIds = array_column($organizations['organizations'], 'id');
                if (!in_array($this->paramConnexion['organizationid'], $organizationIds)) {
                    throw new \Exception('Organization '.$this->paramConnexion['organizationid'].' not found for this Eventbrite token. Organizations available : '.implode(', ', $organizationIds).'.');
                }
                $this->organizationId = $this->paramConnexion['organizationid'];
            } else {
                $this->organizationId = $organizations['organizations'][0]['id'];
            }
            $this->connexion_valide = true;
        } catch (\Exception $e) {
            $error = $e->getMessage().' '.$e->getFile().' '.$e->getLine();
            $this->logger->error($error);

            return ['error' => $error];
        }
    }

    public function get_modules($type = 'source')
    {
        $this->setMetadata();
        $modules = [];
        foreach ($this->moduleConfig as $module => $config) {
            if (!empty($config[$type])) {
                $modules[$module] = $config['label'];
            }
        }

        return $modules;
    }

    public function get_module_fields($module, $type = 'source', $param = null): array
    {
        parent::get_module_fields($module, $type);
        try {
            $this->setMetadata();
            foreach ($this->moduleFieldsMetadata[$module] ?? [] as $name => $field) {
                // Read only fields can't be sent to Eventbrite
                if ('target' == $type && !empty($field['readOnly'])) {
                    continue;
                }
                $this->moduleFields[$name] = array_merge(
                    [
                        'type' => 'varchar(255)',
                        'type_bdd' => 'varchar(255)',
                        'required_relationship' => 0,
                        'relate' => 0,
                    ],
                    array_diff_key($field, array_flip($this->metadataKeys)),
                    // Required fields are used only to create a record
                    ['required' => ('target' == $type && !empty($field['required']) ? 1 : 0)]
                );
            }

            return $this->moduleFields;
        } catch (\Exception $e) {
            $this->logger->error($e->getMessage().' '.$e->getFile().' '.$e->getLine());

            return [];
        }
    }

    public function read($param)
    {
        $result = [];
        $module = $param['module'];
        $config = $this->getModuleConfig($module, 'source');

        // Read a specific record, e.g. a past event (rerun, readrecord command...)
        if (!empty($param['query']['id'])) {
            $record = $this->eventbriteCall('GET', $this->buildEndpoint($config['get'], $this->splitRecordId($module, $config, $param['query']['id'])));
            if (!empty($record)) {
                $result[] = $this->formatRecord($module, $record);
            }

            return $result;
        }

        $query = $config['list']['query'] ?? [];
        // Filter by modification date when the API allows it
        if (!empty($config['list']['changedSinceParam'])) {
            $query[$config['list']['changedSinceParam']] = $this->dateTimeFromMyddleware($param['date_ref']);
        }
        // Performance log
        $readStart = microtime(true);
        $this->readStats = ['pages' => 0, 'records' => 0];
        if (!empty($config['list']['byEvent'])) {
            // One call per event not ended or ended for less than N days
            $eventIds = $this->getRecentEventIds($this->getEventEndedDays($param));
            foreach ($eventIds as $eventId) {
                $result = array_merge($result, $this->readList($module, $config, $this->buildEndpoint($config['list']['endpoint'], ['event_id' => $eventId]), $query, $param['date_ref']));
            }
        } else {
            $result = $this->readList($module, $config, $this->buildEndpoint($config['list']['endpoint']), $query, $param['date_ref']);
        }
        $this->logger->info('Eventbrite read '.$module.' : '.(isset($eventIds) ? count($eventIds).' event(s), ' : '').$this->readStats['pages'].' page(s), '.$this->readStats['records'].' records read, '.count($result).' records kept (date_ref '.$param['date_ref'].'), '.round(microtime(true) - $readStart, 2).' s');

        return $result;
    }

    // Rule params : number of days after the end of an event during which its attendees are still read
    public function getFieldsParamUpd($type, $module): array
    {
        $params = parent::getFieldsParamUpd($type, $module);
        try {
            if ('source' == $type && !empty($this->getModuleConfig($module)['list']['byEvent'])) {
                $params[] = [
                    'id' => 'eventEndedDays',
                    'name' => 'eventEndedDays',
                    'type' => 'text',
                    'label' => 'Read the attendees of the events ended for less than N days (default : '.self::DEFAULT_EVENT_ENDED_DAYS.')',
                    'required' => false,
                ];
            }
        } catch (\Exception $e) {
            $this->logger->error($e->getMessage().' '.$e->getFile().' '.$e->getLine());
        }

        return $params;
    }

    // Read all the pages of a list call, keep only the records changed after the reference date
    protected function readList(string $module, array $config, string $endpoint, array $query, string $dateRef): array
    {
        $result = [];
        $refField = $config['refField'];
        $continuation = '';
        do {
            $query['continuation'] = $continuation;
            $response = $this->eventbriteCall('GET', $endpoint, $query);
            $records = $response[$config['list']['key']] ?? [];
            ++$this->readStats['pages'];
            $this->readStats['records'] += count($records);
            foreach ($records as $record) {
                $record = $this->formatRecord($module, $record);
                // Keep only the records changed after the reference date
                if (
                        !empty($record[$refField])
                    && $this->dateTimeToMyddleware($record[$refField]) > $dateRef
                ) {
                    $result[] = $record;
                }
            }
            $continuation = (!empty($response['pagination']['has_more_items']) ? ($response['pagination']['continuation'] ?? '') : '');
        } while (!empty($continuation));

        return $result;
    }

    // Rule param eventEndedDays, default value if empty
    protected function getEventEndedDays(array $param): int
    {
        $days = trim((string) ($param['ruleParams']['eventEndedDays'] ?? ''));
        if ('' === $days) {
            return self::DEFAULT_EVENT_ENDED_DAYS;
        }
        if (!ctype_digit($days)) {
            throw new \Exception('The rule param eventEndedDays has to be a positive integer (number of days). Value : '.$days.'.');
        }

        return (int) $days;
    }

    // Ids of the events of the organization not ended or ended for less than $days days
    protected function getRecentEventIds(int $days): array
    {
        $limit = (new \DateTime('now', new \DateTimeZone('UTC')))->modify('-'.$days.' days')->format('Y-m-d H:i:s');
        $eventIds = [];
        // Events sorted by start date (newest first). The reading stops at the first page without any event ended after the limit,
        // only if the sort is confirmed by the start dates received (otherwise all the events are read).
        $query = ['time_filter' => 'all', 'status' => 'all', 'order_by' => 'start_desc', 'page_size' => 50];
        $continuation = '';
        $sortedDesc = true;
        $previousStart = null;
        $page = 0;
        do {
            $query['continuation'] = $continuation;
            $response = $this->eventbriteCall('GET', $this->buildEndpoint('organizations/{organization_id}/events/'), $query);
            $events = $response['events'] ?? [];
            ++$page;
            $recentFound = false;
            foreach ($events as $event) {
                $start = $event['start']['utc'] ?? '';
                if (null !== $previousStart && $start > $previousStart) {
                    $sortedDesc = false;
                }
                $previousStart = $start;
                if (
                        !empty($event['end']['utc'])
                    && $this->dateTimeToMyddleware($event['end']['utc']) >= $limit
                ) {
                    $eventIds[] = $event['id'];
                    $recentFound = true;
                }
            }
            $this->logger->info('Eventbrite events page '.$page.' : '.count($events).' events, start from '.($events[0]['start']['utc'] ?? '').' to '.(end($events)['start']['utc'] ?? '').', '.count($eventIds).' events kept (ended after '.$limit.'), sorted by start desc : '.($sortedDesc ? 'yes' : 'no').', pagination : '.json_encode($response['pagination'] ?? []));
            $continuation = (
                    !empty($response['pagination']['has_more_items'])
                && ($recentFound || !$sortedDesc)
                    ? ($response['pagination']['continuation'] ?? '')
                    : ''
            );
        } while (!empty($continuation));

        return array_unique($eventIds);
    }

    protected function create($param, $record, $idDoc = null)
    {
        $module = $param['module'];
        $config = $this->getModuleConfig($module, 'target');
        foreach ($this->moduleFieldsMetadata[$module] as $name => $field) {
            if (!empty($field['required']) && (!isset($record[$name]) || '' === (string) $record[$name])) {
                throw new \Exception('The field '.$name.' is required to create a record in the module '.$module.'.');
            }
        }
        $response = $this->eventbriteCall('POST', $this->buildEndpoint($config['create']), [], $this->buildBody($config, $module, $record, true));
        if (empty($response['id'])) {
            throw new \Exception('No id returned by Eventbrite : '.print_r($response, true));
        }

        return $response['id'];
    }

    protected function update($param, $record, $idDoc = null)
    {
        $module = $param['module'];
        $config = $this->getModuleConfig($module, 'target');
        $targetId = $record['target_id'];
        unset($record['target_id']);
        $body = $this->buildBody($config, $module, $record, false);
        if (!empty($body)) {
            $this->eventbriteCall('POST', $this->buildEndpoint($config['update'], ['id' => $targetId]), [], $body);
        }

        return $targetId;
    }

    public function getRefFieldName($param)
    {
        return $this->getModuleConfig($param['module'])['refField'];
    }

    // Load the modules and fields description (lib/eventbrite/metadata.php)
    protected function setMetadata(): void
    {
        if (!empty($this->moduleConfig)) {
            return;
        }
        require __DIR__.'/lib/eventbrite/metadata.php';
        $this->moduleConfig = $moduleConfig;
        $this->moduleFieldsMetadata = $moduleFields;
        // The id and the reference field are always read
        foreach ($this->moduleConfig as $module => $config) {
            if (!empty($config['refField'])) {
                $this->required_fields[$module] = ['id', $config['refField']];
            }
        }
    }

    // Config of a module, checked for a type (source / target)
    protected function getModuleConfig(string $module, ?string $type = null): array
    {
        $this->setMetadata();
        if (empty($this->moduleConfig[$module])) {
            throw new \Exception('Module '.$module.' unknown.');
        }
        if (null !== $type && empty($this->moduleConfig[$module][$type])) {
            throw new \Exception('The module '.$module.' is not available in '.$type.'.');
        }

        return $this->moduleConfig[$module];
    }

    // Replace the placeholders of an endpoint ({organization_id} and the values in parameter, e.g. {id})
    protected function buildEndpoint(string $endpoint, array $values = []): string
    {
        $values['organization_id'] = $this->organizationId;
        foreach ($values as $name => $value) {
            $endpoint = str_replace('{'.$name.'}', rawurlencode((string) $value), $endpoint);
        }

        return $endpoint;
    }

    // Myddleware id of a record : values of the idFields separated by | (e.g. attendee : <event_id>|<id>)
    protected function buildRecordId(array $config, array $record): string
    {
        $values = [];
        foreach ($config['idFields'] ?? ['id'] as $idField) {
            $values[] = (string) ($record[$idField] ?? '');
        }

        return implode('|', $values);
    }

    // Split a Myddleware id into the idFields, e.g. 123|456 => ['event_id' => 123, 'id' => 456]
    protected function splitRecordId(string $module, array $config, string $recordId): array
    {
        $idFields = $config['idFields'] ?? ['id'];
        $values = explode('|', $recordId, count($idFields));
        if (count($values) != count($idFields)) {
            throw new \Exception('The id of a record of the module '.$module.' has to be <'.implode('>|<', $idFields).'>. Id received : '.$recordId.'.');
        }

        return array_combine($idFields, $values);
    }

    // Eventbrite record to a flat Myddleware record
    protected function formatRecord(string $module, array $record): array
    {
        $result = ['id' => $this->buildRecordId($this->moduleConfig[$module], $record)];
        foreach ($this->moduleFieldsMetadata[$module] as $name => $field) {
            $value = $this->getPathValue($record, $field['path'] ?? $name);
            if (is_bool($value)) {
                $value = ($value ? 1 : 0);
            } elseif (is_array($value)) {
                $value = json_encode($value);
            }
            $result[$name] = $value ?? '';
        }

        return $result;
    }

    // Flat Myddleware record to the body of a create / update call. Empty values aren't sent.
    protected function buildBody(array $config, string $module, array $record, bool $create): array
    {
        $data = [];
        $fields = $this->moduleFieldsMetadata[$module];
        foreach ($record as $name => $value) {
            $field = $fields[$name] ?? null;
            if (
                    null === $field
                || !empty($field['readOnly'])
                || (!$create && !empty($field['createOnly']))
                || null === $value
                || '' === (string) $value
            ) {
                continue;
            }
            // Fields that have to be sent together (e.g. the timezone and the UTC date)
            foreach ($field['requiredWith'] ?? [] as $requiredField) {
                if (!isset($record[$requiredField]) || '' === (string) $record[$requiredField]) {
                    throw new \Exception('The field '.$requiredField.' has to be sent with the field '.$name.'.');
                }
            }
            $this->setPathValue($data, $field['writePath'] ?? $field['path'] ?? $name, $this->formatValue($field['format'] ?? '', $value));
        }
        if (empty($data)) {
            return [];
        }

        return (!empty($config['wrapper']) ? [$config['wrapper'] => $data] : $data);
    }

    // Convert a Myddleware value into an Eventbrite value
    protected function formatValue(string $format, $value)
    {
        switch ($format) {
            case 'bool':
                return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'oui', 'on'], true);
            case 'int':
                return (int) $value;
            case 'datetime':
                return $this->dateTimeFromMyddleware((string) $value);
            case 'html':
                return htmlspecialchars((string) $value, ENT_QUOTES);
            default:
                return (string) $value;
        }
    }

    // Value of a path (e.g. start.utc) in an array
    protected function getPathValue(array $data, string $path)
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    // Set the value of a path (e.g. start.utc) in an array
    protected function setPathValue(array &$data, string $path, $value): void
    {
        $current = &$data;
        foreach (explode('.', $path) as $key) {
            if (!isset($current[$key]) || !is_array($current[$key])) {
                $current[$key] = [];
            }
            $current = &$current[$key];
        }
        $current = $value;
    }

    // 2026-10-23T10:00:00Z to 2026-10-23 10:00:00 (UTC)
    protected function dateTimeToMyddleware($dateTime)
    {
        $dto = new \DateTime($dateTime, new \DateTimeZone('UTC'));
        $dto->setTimezone(new \DateTimeZone('UTC'));

        return $dto->format('Y-m-d H:i:s');
    }

    // 2026-10-23 10:00:00 (UTC, or any date with its timezone) to 2026-10-23T10:00:00Z
    protected function dateTimeFromMyddleware($dateTime)
    {
        $dto = new \DateTime($dateTime, new \DateTimeZone('UTC'));
        $dto->setTimezone(new \DateTimeZone('UTC'));

        return $dto->format('Y-m-d\TH:i:s\Z');
    }

    // Call the Eventbrite API and return the response decoded
    protected function eventbriteCall(string $method, string $endpoint, array $query = [], ?array $body = null): array
    {
        $query = array_filter($query, function ($value) {
            return '' !== $value && null !== $value;
        });
        $curl = curl_init();
        $options = [
            CURLOPT_URL => $this->apiUrl.'/'.$endpoint.(empty($query) ? '' : '?'.http_build_query($query)),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$this->paramConnexion['token'],
                'Content-Type: application/json',
            ],
        ];
        if (null !== $body) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        curl_setopt_array($curl, $options);
        $callStart = microtime(true);
        $rawResponse = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        // Performance log : duration of the call (the token isn't logged)
        $this->logger->info('Eventbrite call '.$method.' '.$options[CURLOPT_URL].' : HTTP '.$httpCode.', '.round(microtime(true) - $callStart, 2).' s (connect '.round(curl_getinfo($curl, CURLINFO_CONNECT_TIME), 2).' s, first byte '.round(curl_getinfo($curl, CURLINFO_STARTTRANSFER_TIME), 2).' s), '.strlen((string) $rawResponse).' bytes');
        if (!empty($curlError)) {
            throw new \Exception('Failed to call Eventbrite ('.$endpoint.') : '.$curlError);
        }
        $response = json_decode($rawResponse, true) ?? [];
        // Record not found when we read it, no error, the record is just not returned
        if (404 == $httpCode && 'GET' == $method) {
            return [];
        }
        if ($httpCode >= 400) {
            throw new \Exception('Eventbrite error '.$httpCode.' ('.$endpoint.') : '.($response['error'] ?? '').' '.($response['error_description'] ?? $rawResponse));
        }

        return $response;
    }
}
