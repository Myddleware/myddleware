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

use App\Solutions\salesforce;
use App\Solutions\solution;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;

class salesforce_v2 extends salesforce {					  
			
	// Parameters list to login to Salesforce
	public function getFieldsLogin(): array
    {
        return array(
                    array(
                            'name' => 'url',
                            'type' => TextType::class,
                            'label' => 'solution.fields.url'
                        ),
                    array(
                            'name' => 'consumerkey',
                            'type' => PasswordType::class,
                            'label' => 'solution.fields.consumerkey'
                        ),
                    array(
                            'name' => 'consumersecret',
                            'type' => PasswordType::class,
                            'label' => 'solution.fields.consumersecret'
                        )
        );
	}
	
	// Token request to connect Salesforce (grant_type client_credentials)
	// The login itself (session cache, new login on expired session) is managed by the parent class
	protected function getTokenRequest(): array
	{
		return array(
			'url' => $this->paramConnexion['url'].'/services/oauth2/token',
			'fields' => array(
				'grant_type' => 'client_credentials',
				'client_id' => $this->paramConnexion['consumerkey'],
				'client_secret' => $this->paramConnexion['consumersecret'],
			)
		);
	}

	// Authorization header sent with each API call
	protected function getAuthorizationHeader(): string
	{
		return 'Authorization: Bearer '.$this->getAccessToken();
	}

    // Build the direct link to the record (used in data transfer view)
    public function getDirectLink($rule, $document, $type): string
    {
        // Get url, module and record ID depending on the type
        if ('source' == $type) {
            $url = $this->getConnectorParam($rule->getConnectorSource(), 'url');
            $recordId = $document->getSource();
        } else {
            $url = $this->getConnectorParam($rule->getConnectorTarget(), 'url');
            $recordId = $document->gettarget();
        }
		return $url.'/'.$recordId;
    }
}
