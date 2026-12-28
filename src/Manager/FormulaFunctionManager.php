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

namespace App\Manager;

use App\Entity\DocumentRelationship as DocumentRelationship;
use App\Service\DebugLogger;

class FormulaFunctionManager
{
    protected array $names = ['changeTimeZone', 'changeFormatDate', 'changeValue', 'changeMultiValue', 'getValueFromArray','lookup','getRecord','getRecords','generateError'];
    protected string $path = "App\Manager\FormulaFunctionManager::";
    private DebugLogger $debugLogger;
    // Connected solutions used by getRecord/getRecords, indexed by connector id
    private static array $connectedSolutions = [];
    // Duration (seconds) during which a connection is reused before a new login is done
    private const CONNECTION_REUSE_TTL = 600;

    public function __construct(DebugLogger $debugLogger)
    {
        $this->debugLogger = $debugLogger;
    }

    public function getNamesFunctions(): array
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, []);
        $__debugReturn = null;
        try {
            return $__debugReturn = $this->names;
        } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    public function getPathFunctions(): array
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, []);
        $__debugReturn = null;
        try {
            $return = [];
            foreach ($this->names as $name) {
                $return[] = $this->path.$name;
            }

            return $__debugReturn = $return;
        } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    public function addPathFunctions($formula)
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['formula' => $formula]);
        $__debugReturn = null;
        try {
            if (!empty($this->names)) {
                foreach ($this->names as $name) {
                    $formula = str_replace($name.'(', $this->path.$name.'(', $formula);
                }
            }

            return $__debugReturn = $formula;
        } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    public static function changeTimeZone($dateToChange, $oldTimeZone, $newTimeZone)
    {
        if (empty($dateToChange)) {
            return;
        }
        $date = date_create($dateToChange, timezone_open($oldTimeZone));
        date_timezone_set($date, timezone_open($newTimeZone));

        return date_format($date, 'Y-m-d H:i:s');
    }

    public static function changeFormatDate($dateToChange, $oldFormat, $newFormat)
    {
        if (empty($dateToChange)) {
            return;
        }
        $date = \DateTime::createFromFormat($oldFormat, $dateToChange);

        return date_format($date, $newFormat);
    }

    public static function changeValue($var, $arrayKeyToValue, $acceptNull = null)
    {
        // Transform string into an array
		// Change first and last characters (parentheses) by accolades
		// Replace ' before and after , and : by " (manage space before , and :)
        $arrayKeyToValue = json_decode('{"'.str_replace([ ':\'', '\':',  ': \'', '\' :', ',\'', '\',', ', \'', '\' ,'], [ ':"', '":', ':"', '":', ',"', '",', ',"', '",'], substr($arrayKeyToValue,2,-2)).'"}', true);
        if (in_array($var, array_keys($arrayKeyToValue))) {
            return $arrayKeyToValue[$var];
        }
        if (!empty($acceptNull)) {
            return '';
        }
		throw new \Exception('Value '.$var.' not found in the array '.print_r($arrayKeyToValue,1).'. ');
    }
	
    public static function generateError($message)
    {
		throw new \Exception($message);
    }
	
    public static function changeMultiValue($var, $arrayKeyToValue, $delimiter)
    {
        // Transform string into an array
		// Change first and last characters (parentheses) by accolades
		// Replace ' before and after , and : by " (manage space before , and :)
        $return = '';
        $arrayVar = explode($delimiter, $var);
        if (!empty($arrayVar)) {
            $arrayKeyToValue = json_decode('{"'.str_replace([ ':\'', '\':',  ': \'', '\' :', ',\'', '\',', ', \'', '\' ,'], [ ':"', '":', ':"', '":', ',"', '",', ',"', '",'], substr($arrayKeyToValue,2,-2)).'"}', true);
            foreach ($arrayVar as $varValue) {
                // Transform string into an array
                if (!empty($arrayKeyToValue[$varValue])) {
                    // Prepare return value
                    $return .= $arrayKeyToValue[$varValue].$delimiter;
                }
            }

            return rtrim($return, $delimiter);
        }
    }

    public static function getValueFromArray($key, $array)
    {
        if (!empty($array[$key])) {
            return $array[$key];
        }
    }
	
	public static function lookup($entityManager, $connection, $currentRule, $docId, $myddlewareUserId, $sourceFieldName, $field, $rule, $errorIfEmpty=false, $errorIfNotFound=true, $parent=false, $forceDirection=null)
	{
		// Manage error if empty
		if (empty($field)) {
			if ($errorIfEmpty) {
				throw new \Exception('The field '.$sourceFieldName.' is empty. Failed to find the relate value. ');
			} else {
				return '';
			}
		}
		// In case of simulation during rule creation (not edition), we don't have the current rule id.
		// $currentRule contains the connectors and modules of the rule, or 0 if they are unknown (direction = 1 by default)
		if ($forceDirection !== null) {
			$direction = $forceDirection;
		} elseif ($currentRule === 0) {
			$direction = 1;
		} else {
			// Get rules detail
			$ruleQuery = "SELECT * FROM rule WHERE id = :ruleId";
			$stmt = $connection->prepare($ruleQuery);
			if (is_array($currentRule)) {
				$ruleRef = $currentRule;
			} else {
				$stmt->bindValue(':ruleId', $currentRule);
				$result = $stmt->executeQuery();
				$ruleRef = $result->fetchAssociative();
			}
			$stmt->bindValue(':ruleId', $rule);
			$result = $stmt->executeQuery();
			$ruleLink = $result->fetchAssociative();
		}

		// Query to search the relate record id is different depending on the direction of the relationship
		// We order the result by date_modified to be sure we retrieve the lastest target id sent
		if (
			(
					!empty($ruleRef)
				AND empty($direction)
				AND	$ruleRef['conn_id_source'] == $ruleLink['conn_id_source']
				AND	$ruleRef['conn_id_target'] == $ruleLink['conn_id_target']
			)  
			// In case of the linked rule has the target connector = source connector, we use module to get the direction of the relationship 
			OR (
					!empty($ruleRef)
				AND empty($direction)
				AND $ruleLink['conn_id_target'] == $ruleLink['conn_id_source']
				AND	(
						$ruleRef['module_source'] == $ruleLink['module_source']
					 OR $ruleRef['module_target'] == $ruleLink['module_target']
				)
			) 
			OR (
					!empty($direction)
				AND $direction == '1'
			)
		){
			$sqlParams = "	SELECT 
									target_id record_id,
									GROUP_CONCAT(DISTINCT document.id ORDER BY document.source_date_modified DESC) document_id,
									GROUP_CONCAT(DISTINCT document.type) types,
									MAX(document.date_created) date_created
								FROM document 
								WHERE  
										document.rule_id = :ruleRelateId
									AND document.source_id = :record_id
									AND document.deleted = 0
									AND document.target_id != ''
									AND (
											document.global_status = 'Close'
										 OR document.status = 'No_send'
									)
								GROUP BY target_id
								HAVING types NOT LIKE '%D%'
								ORDER BY date_created DESC
								LIMIT 1";
			$direction = 1;
		} elseif (
			(
					!empty($ruleRef)
				AND empty($direction)
				AND	$ruleRef['conn_id_source'] == $ruleLink['conn_id_target']
				AND	$ruleRef['conn_id_target'] == $ruleLink['conn_id_source']
			)
			// In case of the linked rule has the target connector = source connector, we use module to get the direction of the relationship 
			OR (
					!empty($ruleRef)
				AND empty($direction)
				AND $ruleLink['conn_id_target'] == $ruleLink['conn_id_source']
				AND	(
						$ruleRef['module_source'] == $ruleLink['module_target']
					 OR $ruleRef['module_target'] == $ruleLink['module_source']
				)
			)
			OR (
					!empty($direction)
				AND $direction == '-1'
			)
		){
			$sqlParams = "	SELECT 
								source_id record_id,
								GROUP_CONCAT(DISTINCT document.id ORDER BY document.source_date_modified DESC) document_id,
								GROUP_CONCAT(DISTINCT document.type) types,
								MAX(document.date_created) date_created
							FROM document
							WHERE  
									document.rule_id = :ruleRelateId
								AND document.source_id != ''
								AND document.deleted = 0
								AND document.target_id = :record_id
								AND (
										document.global_status = 'Close'
									 OR document.status = 'No_send'
								)
							GROUP BY source_id
							HAVING types NOT LIKE '%D%'
							ORDER BY date_created DESC
							LIMIT 1";
			$direction = -1;
		} else {
			throw new \Exception('The connectors do not match between rule '.(is_array($currentRule) ? '(not saved)' : $currentRule).' and rule '.$rule.'. ');
		}
		// Get the record id
		$stmt = $connection->prepare($sqlParams);
		$stmt->bindValue(':ruleRelateId', $rule);
		$stmt->bindValue(':record_id', $field);
		$result = $stmt->executeQuery();
		$result = $result->fetchAssociative();
		// Manage error if no result found
		if (empty($result['record_id'])) {
			if ($errorIfNotFound) {
				// If no target id found, we check if the parent has been filtered, in this case we filter the relate document too
				$documentSearch = self::searchRelateDocumentByStatus($connection, $rule, $field, 'Filter', $direction);
				if (!empty($documentSearch['id'])) {
					// Return a code with the parent documcnet id
					throw new \Exception('mdw_set_filter_status;'.$documentSearch['id']);
				}
				throw new \Exception('Failed to retrieve a related document. No data for the field '.$sourceFieldName.'. There is not record with the ID '.('1' == $direction ? 'source' : 'target').' '.$field.' in the rule '.($ruleLink['name'] ?? $rule).'. This document is queued. ');
			} else {
				return '';
			}
		}
		// In cas of several document found we get only the last one
		if (
				!empty($result['document_id'])
			AND strpos($result['document_id'], ',')
		) {
			$documentList = explode(',',$result['document_id']);
			$result['document_id'] = $documentList[0];
		}
		// No doc id in case of simulation
		if (!empty($docId)) {
			// Add the relationship in the table document Relationship
			try {
				$documentRelationship = new DocumentRelationship();
				$documentRelationship->setDocId($docId);
				$documentRelationship->setDocRelId($result['document_id']);
				$documentRelationship->setDateCreated(new \DateTime());
				$documentRelationship->setCreatedBy((int) $myddlewareUserId);
				$documentRelationship->setSourceField($sourceFieldName);
				$entityManager->persist($documentRelationship);
			} catch (\Exception $e) {
				throw new \Exception('Failed to save the document relationship for the field '.$sourceFieldName.' : '.$e->getMessage().' '.$e->getFile().' Line : ( '.$e->getLine().' )');
			}
		}
		return $result['record_id'];
    }
	
	// Search relate document by status
    protected static function searchRelateDocumentByStatus($connection, $ruleRelationship, $record_id, $status, $direction)
    {
        try {
            // We use differents queries depending on the rule 's direction
            if ('-1' == $direction) {
                $sqlParams = '	SELECT *								
								FROM document
								WHERE  
										document.rule_id = :ruleRelateId 
									AND document.target_id = :record_id 
									AND document.status = :status 
									AND document.deleted = 0 
								LIMIT 1';
            } elseif ('1' == $direction) {
                $sqlParams = '	SELECT *
								FROM document 
								WHERE  
										document.rule_id = :ruleRelateId 
									AND document.source_id = :record_id 
									AND document.status = :status 
									AND document.deleted = 0 
								LIMIT 1';
            } 
            $stmt = $connection->prepare($sqlParams);
            $stmt->bindValue(':ruleRelateId', $ruleRelationship);
            $stmt->bindValue(':record_id', $record_id);
            $stmt->bindValue(':status', $status);
            $result = $stmt->executeQuery();
            $result = $result->fetchAssociative();
            if (!empty($result['id'])) {
                return $result;
            }
        } catch (\Exception $e) {
            return null;
        }
        return null;
    }
	
	public static function getRecord($entityManager, $connection, $solutionManager, $connectorId, $module, $fields, $searchValue, $searchField = 'id', $errorIgnore = false)
	{
		$query = self::getSearchQuery($searchField, $searchValue, $errorIgnore, 'getRecord');
		if (null === $query) {
			return null;
		}
		$solution = self::getConnectedSolution($entityManager, $connection, $solutionManager, $connectorId, $errorIgnore, 'getRecord', $module, implode(',', $query));
		if (null === $solution) {
			return null;
		}
		try {
			// Prepare parameters t read the data
			$read['module'] = $module;
			$read['fields'] = explode(',',$fields);
			$read['offset'] = 0;
			$read['limit'] = 1;
			$searchFields = array_map('strval', array_keys($query));
			$read['query'] = $query;
			$read['fields'] = array_unique(array_merge($read['fields'], $searchFields));
			$read['call_type'] = 'getRecord';
			$read['ruleParams']['mode'] = '0';
			$read['ruleParams']['fieldId'] = $searchFields[0];
			// Required field but not used because query is used
			$read['date_ref'] = '1970-01-01 00:00:00';
			// Not used because query is used but required for some solutions 
			$read['ruleParams']['fieldDateRef'] = $searchFields[0];
			// Read data from the solution
			$data = $solution->readData($read);
			if (empty($data['values'])) {
				throw new \Exception('getRecord : Failed to find the record with value '.implode(',', $query).' in the module '.$module.'.');
			}
			return (object)(current($data['values']));
        } catch (\Exception $e) {
            // The value stays empty when the record isn't found or can't be read, so the document isn't blocked
        }
		return null;
	}
	
	public static function getRecords($entityManager, $connection, $solutionManager, $connectorId, $module, $field, $searchValue, $searchField = 'id', $errorIgnore = false)
	{
		$query = self::getSearchQuery($searchField, $searchValue, $errorIgnore, 'getRecords');
		if (null === $query) {
			return null;
		}
		$solution = self::getConnectedSolution($entityManager, $connection, $solutionManager, $connectorId, $errorIgnore, 'getRecords', $module, implode(',', $query));
		if (null === $solution) {
			return null;
		}
		try {
			// Prepare parameters t read the data
			$read['module'] = $module;
			$read['fields'] = [$field,'id'];
			$read['offset'] = 0;
			$read['limit'] = 1000;
			$searchFields = array_map('strval', array_keys($query));
			$read['query'] = $query;
			$read['fields'] = array_unique(array_merge($read['fields'], $searchFields));
			$read['call_type'] = 'getRecords';
			$read['ruleParams']['mode'] = '0';
			$read['ruleParams']['fieldId'] = $searchFields[0];
			// Required field but not used because query is used
			$read['date_ref'] = '1970-01-01 00:00:00';
			// Not used because query is used but required for some solutions 
			$read['ruleParams']['fieldDateRef'] = $searchFields[0];
			// Read data from the solution
			$data = $solution->readData($read);
			if (empty($data['values'])) {
				throw new \Exception('getRecords : Failed to find the record with value '.implode(',', $query).' in the module '.$module.'.');
			}
			foreach($data['values'] as $key => $record) {
				$result[] = $record[$field];
			}
			return $result;
        } catch (\Exception $e) {
            // The value stays empty when the record isn't found or can't be read, so the document isn't blocked
        }
		return null;
	}
	
	// Search criteria of getRecord/getRecords: field => value. Several fields are separated by commas, and so are their values.
	// The values can also be an array, when they contain commas. Return null only if the errors are ignored
	private static function getSearchQuery($searchField, $searchValue, $errorIgnore, $function): ?array {
		$searchFields = explode(',', (string) $searchField);
		if (is_array($searchValue)) {
			$searchValues = array_values($searchValue);
		} else {
			// With only one field, a comma belongs to the value (e.g. "Smith, John")
			$searchValues = 1 === count($searchFields) ? [(string) $searchValue] : explode(',', (string) $searchValue);
		}
		if (count($searchFields) !== count($searchValues)) {
			if ($errorIgnore) {
				return null;
			}
			throw new \Exception($function.' : Number of search fields and search values has to be the same. You have '.count($searchFields).' search fields and '.count($searchValues).' search values. If a value contains a comma, use an array: ["value 1", "value 2"].');
		}
		return array_combine($searchFields, $searchValues);
	}

	// Solution connected for getRecord/getRecords. A failed connection is an error, otherwise an empty value would be sent to the target.
	// Return null only if the errors are ignored
	private static function getConnectedSolution($entityManager, $connection, $solutionManager, $connectorId, $errorIgnore, $function, $module, $searchValue) {
		try {
			$connectionSolution = self::connectionSolution($entityManager, $connection, $solutionManager, $connectorId);
			if (!empty($connectionSolution['connexion_valide'])) {
				return $connectionSolution['solution'];
			}
			$error = $connectionSolution['error'];
		} catch (\Throwable $e) {
			$error = $e->getMessage();
		}
		if ($errorIgnore) {
			return null;
		}
		throw new \Exception($function.' : Failed to connect to the connector '.$connectorId.' to read the module '.$module.' with the value '.$searchValue.'. '.$error);
	}

	// Connect to the source or target application
	// The connection is kept for each connector, so getRecord/getRecords don't login for each document
	private static function connectionSolution($entityManager, $connection, $solutionManager, $connectorId) {
		try {
			// Reuse the connection if it has been opened recently for this connector
			if (
					!empty(self::$connectedSolutions[$connectorId])
				and !empty(self::$connectedSolutions[$connectorId]['solution']->connexion_valide)
				and (time() - self::$connectedSolutions[$connectorId]['time']) < self::CONNECTION_REUSE_TTL
			) {
				return array('connexion_valide' => true, 'solution' => self::$connectedSolutions[$connectorId]['solution']);
			}
			unset(self::$connectedSolutions[$connectorId]);

			// Get the name of the application			
		    $sql = "SELECT solution.name  
		    		FROM connector
						INNER JOIN solution 
							ON solution.id  = connector.sol_id
		    		WHERE connector.id = :connId";
		    $stmt = $connection->prepare($sql);
			$stmt->bindValue(":connId", $connectorId);
			$result = $stmt->executeQuery();
            $r = $result->fetchAssociative();
			if (empty($r)) {
				throw new \Exception('The connector '.$connectorId.' does not exist.');
			}
			$solutionName = $r['name'];
		
 			// Get params connection
		    $sql = "SELECT id, conn_id, name, value
		    		FROM connectorparam 
		    		WHERE conn_id = :connId";
		    $stmt = $connection->prepare($sql);
			$stmt->bindValue(":connId", $connectorId);
			$resultConn = $stmt->executeQuery();
            $tab_params = $resultConn->fetchAllAssociative();
			
			// Prepare the parameters
			$params = array();
			if(!empty($tab_params)) {
				foreach ($tab_params as $key => $value) {
					$params[$value['name']] = $value['value'];
					$params['ids'][$value['name']] = array('id' => $value['id'],'conn_id' => $value['conn_id']);
				}			
			}
			// Login to the application
			$solution = $solutionManager->get($r['name']);			
            $solution->setApi(0);			
            $loginResult = $solution->login($params);		
            $c = (($solution->connexion_valide) ? true : false);
			// Keep the connection to reuse it for the next getRecord/getRecords
			if ($c) {
				self::$connectedSolutions[$connectorId] = array('solution' => $solution, 'time' => time());
			}
			return array('connexion_valide' => $c, 'solution' => $solution, 'error' => (string) ($loginResult['error'] ?? ''));
		} catch (\Exception $e) {
			throw new \Exception('Error : '.$e->getMessage().' '.$e->getFile().' Line : ( '.$e->getLine().' )');
		}	
		return $connexion_valide;		
	}
}
