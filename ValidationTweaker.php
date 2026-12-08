<?php

namespace Nottingham\ValidationTweaker;

class ValidationTweaker extends \ExternalModules\AbstractExternalModule
{
	const VTYPE = 'text_validation_type_or_show_slider_number';
	const VMIN = 'text_validation_min';



	// Logic to be run before the page is rendered.

	public function redcap_every_page_before_render()
	{
		// Determine whether this is a data entry page or survey page.
		$isDataEntryPage = ( substr( PAGE_FULL, strlen( APP_PATH_WEBROOT ), 10 ) == 'DataEntry/' );
		$isSurveyPage = ( substr( PAGE_FULL, 0, strlen( APP_PATH_SURVEY ) ) == APP_PATH_SURVEY );

		// If this isn't a survey page and a user is not logged in, exit here.
		if ( ! $isSurveyPage && ! defined('USERID') )
		{
			return;
		}

		// If a survey page, and the skip validation option is enabled and has been used,
		// temporarily deem all required fields to be not required.
		if ( $isSurveyPage && $this->getProjectSetting( 'survey-skip-validate' ) &&
		     $_SERVER['REQUEST_METHOD'] == 'POST' )
		{
			$skipValidate = isset( $_GET['__skipvalidate'] );
			$prevFields = true;
			foreach ($GLOBALS['Proj']->metadata as $fieldName => $fieldData)
			{
				$submittedField = isset( $_POST[ $fieldName ] );
				if ( $submittedField )
				{
					$prevFields = false;
				}
				if ( ( $skipValidate && $submittedField ) || $prevFields )
				{
					$GLOBALS['Proj']->metadata[$fieldName]['field_req'] = 0;
				}
			}
		}

		// Convert @DEFAULT-CALC and @RANDOMNUMBER action tags to default values on data entry forms
		// and survey pages. This is done here as it may be too late when other hooks are called.
		// For surveys, also enforce values validation here.
		if ( $isDataEntryPage || $isSurveyPage )
		{
			if ( $isDataEntryPage )
			{
				$record = intval( $_GET['id'] );
				$eventID = intval( $_GET['event_id'] );
				$instance = intval( $_GET['instance'] ?? 1 );
				$instrument = $_GET['page'];
			}
			else
			{
				$record = $this->query( 'SELECT r.record FROM redcap_surveys_participants p ' .
				                        'JOIN redcap_surveys_response r ON p.participant_id = ' .
				                        'r.participant_id WHERE hash = ?', [ $_GET['s'] ] )
				                        ->fetch_assoc()['record'];
				$eventID = $GLOBALS['survey_context']['event_id'];
				$instance = intval( $_GET['instance'] ?? 1 );
				$instrument = $GLOBALS['survey_context']['form_name'];
				$this->performSurveyValuesValidate( $instrument );
			}
			$this->performDefaultValues( $instrument, $record, $eventID, $instance );
		}
	}



	// Amend the list of action tags (accessible from the add/edit field window in the instrument
	// designer) when features which provide extra action tags are enabled.

	public function redcap_every_page_top()
	{
		if ( substr( PAGE_FULL, strlen( APP_PATH_WEBROOT ), 26 ) == 'Design/online_designer.php' ||
		     substr( PAGE_FULL, strlen( APP_PATH_WEBROOT ), 22 ) == 'ProjectSetup/index.php' )
		{
			$listRemoveActionTags = [];
			if ( ! $this->getSystemSetting( 'enable-default-calc' ) )
			{
				$listRemoveActionTags[] = '@DEFAULT-CALC';
			}
			if ( ! $this->getSystemSetting( 'enable-regex' ) )
			{
				$listRemoveActionTags[] = '@REGEX';
			}
			if ( ! $this->getSystemSetting( 'enable-randomnumber' ) )
			{
				$listRemoveActionTags[] = '@RANDOMNUMBER';
			}
			if ( ! empty( $listRemoveActionTags ) )
			{
				$this->provideActionTagRemove( $listRemoveActionTags );
			}
		}
	}



	// Provide the features on data entry forms (not surveys).

	public function redcap_data_entry_form_top( $project_id, $record, $instrument, $event_id,
	                                            $group_id=null, $repeat_instance=1 )
	{
		$this->outputDateValidation( $instrument, $record, $event_id, $repeat_instance );
		$this->outputLogicRegexValidation( $instrument, $record, $event_id, $repeat_instance );
		$this->outputEnforceValidation( $instrument );
		$this->outputBaselineDateRecede( $record, $event_id, $repeat_instance );
	}



	// Provide the features on surveys.

	public function redcap_survey_page_top( $project_id, $record, $instrument, $event_id,
	                                        $group_id=null, $survey_hash=null, $response_id=null,
	                                        $repeat_instance=1 )
	{
		$this->outputDateValidation( $instrument, $record, $event_id, $repeat_instance );
		$this->outputLogicRegexValidation( $instrument, $record, $event_id, $repeat_instance );
		$this->outputSurveyValidationSkip( $instrument );
	}



	// Provide the recede baseline date option.

	protected function outputBaselineDateRecede( $record, $eventID, $instance )
	{
		if ( $this->getProjectStatus() != 'DEV' &&
		     $this->query( 'SELECT `value` v FROM redcap_config WHERE field_name = ?',
		                   ['is_development_server'] )->fetch_assoc()['v'] != '1' )
		{
			return;
		}
		$dateField = $this->getProjectSetting( 'baseline-date' );
		if ( $dateField == '' )
		{
			return;
		}
		$recedeURL = preg_replace( '!^https?://[^/]*!', '', $this->getUrl( 'bdrecede.php' ) );
		$recedeURL .= '&record=' . rawurlencode( $record ) . '&event_id=' . intval( $eventID ) .
		              '&instance=' . intval( $instance );
		$recedeURL = $this->escape( $recedeURL );

			// Output JavaScript to show the recede baseline date popup.
?>
<script type="text/javascript">
$(function()
{
  var vRecedeIcon = $('<a href="#"><i class="fas fa-clock-rotate-left"></i></a>')
  vRecedeIcon.attr('title','Recede baseline date')
  vRecedeIcon.on('click',function( ev )
  {
    ev.preventDefault()
    simpleDialog( '<table><tr><td style="padding-right:20px">Interval</td><td><input ' +
                  'type="number" name="rbd:interval" value="1" min="1" style="width:4em"> &nbsp;' +
                  'days</td><td></td></tr><tr><td>Iterations</td><td><input type="number" ' +
                  'name="rbd:iterations" value="1" min="1" max="150" style="width:4em"></td><td>' +
                  '<input type="checkbox" name="rbd:slow"> Slow iterations</td></tr><tr><td ' +
                  'colspan="3" style="font-size:0.8em">The date value will be updated in the ' +
                  'background. It is recommended that you do not save this form until this ' +
                  'process has had time to complete.<br>Each iteration will take 10 seconds (or ' +
                  '1 minute if <i>slow iterations</i> is selected).</td></tr></table>',
                  'Recede baseline date', null, 475, null, null,
                  function ()
                  {
                    var vRecedeURL = $('<span></span>').html('<?php echo $recedeURL; ?>').text()
                    vRecedeURL += '&interval=' + $('[name="rbd:interval"]').val()
                    vRecedeURL += '&iterations=' + $('[name="rbd:iterations"]').val()
                    if ( $('[name="rbd:slow"]').prop('checked') )
                    {
                      vRecedeURL += '&slow=1'
                    }
                    $.get( vRecedeURL )
                    vRecedeIcon.css('display','none')
                  })
  })
  $('[name="<?php echo $dateField; ?>"]').parents('td').first().append('&nbsp;&nbsp;')
  $('[name="<?php echo $dateField; ?>"]').parents('td').first().append( vRecedeIcon )
})
</script>
<?php


	}



	// Amend date field validation to block future dates as required.

	protected function outputDateValidation( $instrument, $record, $eventID, $instance )
	{
		$blockFutureDates = $this->getProjectSetting( 'no-future-dates' );

		// Stop here if date validation disabled.
		if ( ! $blockFutureDates )
		{
			return;
		}

		$listDateFields = [];
		$listFormFields = \REDCap::getDataDictionary( 'array', false, true, $instrument );

		// Apply the validation to each date field on the form as required.
		foreach ( $listFormFields as $fieldName => $infoField )
		{
			// Skip non date/datetime fields.
			if ( $infoField[ 'field_type' ] != 'text' ||
			     ( substr( $infoField[ self::VTYPE ], 0, 5 ) != 'date_' &&
			       substr( $infoField[ self::VTYPE ], 0, 9 ) != 'datetime_' ) )
			{
				continue;
			}
			$annotation = \Form::replaceIfActionTag( $infoField[ 'field_annotation' ],
			                                         $this->getProjectId(), $record,
			                                         $eventID, $instrument, $instance );
			$noFutureDate = !preg_match( '/@ALLOWFUTURE(\s|$)/', $annotation );
			if ( $noFutureDate )
			{
				if ( substr( $infoField[ self::VTYPE ], 0, 17 ) == 'datetime_seconds_' )
				{
					$fieldLength = 19;
				}
				elseif ( substr( $infoField[ self::VTYPE ], 0, 9 ) == 'datetime_' )
				{
					$fieldLength = 16;
				}
				else
				{
					$fieldLength = 10;
				}

				$listDateFields[ $fieldName ] = [ 'type' => $infoField[ self::VTYPE ],
				                                  'len' => $fieldLength ];
			}
		}

		if ( count( $listDateFields ) > 0 )
		{


			// Output JavaScript to apply the date validation.
?>
<script type="text/javascript">
$(function()
{
  var vFields = JSON.parse( $('<div></div>')
                      .html('<?php echo $this->escape( json_encode($listDateFields) ); ?>').text() )
  var vNow = new Date()
  vNow = new Date( vNow.getTime() - ( vNow.getTimezoneOffset() * 60000 ) )
  vNow = vNow.toISOString().replace( 'T', ' ' )
  Object.keys( vFields ).forEach( function( vFieldName )
  {
    var vFieldObj = $('input[name="' + vFieldName + '"]')
    if ( vFieldObj.length < 1 )
    {
      return
    }
    vFieldObj = vFieldObj[0]
    var vFieldData = vFields[ vFieldName ]
    var vOldBlur = vFieldObj.onblur
    if ( vOldBlur === null )
    {
      vFieldObj.onblur = function()
      {
        redcap_validate( this, '', 'now', 'hard', vFieldData.type, 1 )
      }
    }
    else
    {
      var vNotAfter = vNow.slice( 0, vFieldData.len )
      var vFuncStrParts = vOldBlur.toString().match(/redcap_validate\((.*?,.*?,)(.*?)(,.*)\)/)
      var vFuncStrStart = vFuncStrParts[1]
      var vLatest = vFuncStrParts[2]
      var vFuncStrEnd = vFuncStrParts[3]
      if ( vLatest == '' || vLatest == "''" )
      {
        vLatest = ( vFieldData.len == 10 ? "'today'" : "'now'" )
      }
      else if ( vNotAfter != '' && vLatest != 'today' && vLatest != 'now' )
      {
        vLatest = "(((" + vLatest + ")==''||(" + vLatest + ").localeCompare('" + vNotAfter +
                  "')>0)?'" + ( vFieldData.len == 10 ? 'today' : 'now' ) + "':(" + vLatest + "))"
      }
      vFieldObj.onblur = new Function( 'redcap_validate(' + vFuncStrStart +
                                       vLatest + vFuncStrEnd + ')' )
    }
  })
})
</script>
<?php


		}
	}



	// Output JavaScript to prevent form submission (with status = complete) when a field contains
	// an invalid value, or a required field has not been completed.

	protected function outputEnforceValidation( $instrument )
	{
		// Stop here if validation enforcement is disabled.
		if ( ! $this->getProjectSetting( 'enforce-validation' ) )
		{
			return;
		}

		// Check if any enforcement exemptions apply to this form.
		$checkReqFields = true;
		$checkValues = true;
		if ( $this->getProjectSetting( 'enforce-validation-exempt-forms' ) )
		{
			$listExemptForms = $this->getProjectSetting( 'enforce-validation-exempt-form' );
			$listExemptModes = $this->getProjectSetting( 'enforce-validation-exempt-mode' );
			for ( $i = 0; $i < count( $listExemptForms ); $i++ )
			{
				if ( $listExemptForms[$i] == $instrument )
				{
					if ( $listExemptModes[$i] == 'A' )
					{
						// Exempt from all validation enforcement.
						return;
					}
					if ( $listExemptModes[$i] == 'R' )
					{
						// Exempt from required field enforcement.
						$checkReqFields = false;
					}
					if ( $listExemptModes[$i] == 'V' )
					{
						// Exempt from value validation enforcement.
						$checkValues = false;
					}
					break;
				}
			}
		}

		// Identify required fields.
		$reqFields = '';
		if ( $checkReqFields )
		{
			$listFormFields = \REDCap::getDataDictionary( 'array', false, true, $instrument );
			foreach ( $listFormFields as $fieldName => $infoField )
			{
				if ( $infoField['required_field'] == 'y' )
				{
					switch ( $infoField['field_type'] )
					{
						case 'notes':
							$fieldSelector = 'textarea[name="' . $fieldName . '"]';
							break;
						case 'dropdown':
						case 'sql':
							$fieldSelector = 'select[name="' . $fieldName . '"]';
							break;
						case 'checkbox':
							$fieldSelector = 'input[name="__chkn__' . $fieldName . '"]';
							break;
						default:
							$fieldSelector = 'input[name="' . $fieldName . '"]';
							break;
					}
					$reqFields .= ( ( $reqFields == '' ) ? '' : ', ' ) . '#' . $fieldName .
					              '-tr:visible ' . $fieldSelector . ', span.rc-field-embed[var="' .
					              $fieldName . '"]:visible ' . $fieldSelector;
				}
			}
		}

		// Generate the alert text.
		$enforceText = 'Please ' . ( $checkReqFields ? 'answer all required fields ' : '' ) .
		               ( $checkReqFields && $checkValues ? 'and ' : '' ) .
		               ( $checkValues ? 'fix any field validation errors ' : '' ) .
		               'before submitting the form as complete.';
		$enforceText = json_encode( $enforceText );

		// Output JavaScript.
?>
<script type="text/javascript">
$(function()
{
  $('#valtext_rangesoft2').text('Please check.')
  $('input:visible, textarea:visible, select:visible').each( function()
  {
    if ( typeof this.onblur == 'function' )
    {
      this.onblur.call( this )
    }
  })
  var vFnEnforceValidation = function()
  {
    if ( ['','0','1'].includes( $('select[name="<?php echo $instrument; ?>_complete"]').val() ) )
    {
      return true
    }
    if ( <?php echo $checkValues ? 'true' : 'false'; ?> &&
         $('input[style*="background-color: rgb(255, 183, 190)"]:visible, ' +
           'textarea[style*="background-color: rgb(255, 183, 190)"]:visible, ' +
           'select[style*="background-color: rgb(255, 183, 190)"]:visible').length > 0 )
    {
      return false
    }
    var vIsValid = true
    var vCheckboxValid = {}
    var vCheckboxNames = []
    $('<?php echo $reqFields; ?>').each( function()
    {
      if ( $(this).attr('type') == 'checkbox' )
      {
        if ( vCheckboxValid[ $(this).attr('name') ] === undefined )
        {
          vCheckboxValid[ $(this).attr('name') ] = false
          vCheckboxNames.push( $(this).attr('name') )
        }
        if ( $(this).prop('checked') )
        {
          vCheckboxValid[ $(this).attr('name') ] = true
        }
      }
      else if ( $(this).val() === '' )
      {
        vIsValid = false
      }
    })
    if ( vIsValid )
    {
      vCheckboxNames.forEach( function( vCheckboxName )
      {
        if ( ! vCheckboxValid[ vCheckboxName ] &&
             $( '#' + vCheckboxName.substring(8) + '_MDLabel' ).text() == '' )
        {
          vIsValid = false
        }
      })
    }
    return vIsValid
  }

  var vFnOldDataEntrySubmit = dataEntrySubmit
  dataEntrySubmit = function ( ob )
  {
    if ( ( ( typeof ob == 'string' && ob != 'submit-btn-deleteform' ) ||
           ( typeof ob == 'object' && ob.name != 'submit-btn-deleteform' ) ) &&
         ! vFnEnforceValidation() )
    {
      simpleDialog( <?php echo $enforceText; ?> )
      return false
    }
    return vFnOldDataEntrySubmit( ob )
  }
})
</script>
<?php


	}



	// Output JavaScript to perform logic and regular expression validation on fields.

	protected function outputLogicRegexValidation( $instrument, $record, $eventID, $instance )
	{
		// Check if regular expression validation is enabled.
		$allowedRegex = $this->getSystemSetting( 'enable-regex' );

		// Get and check the regular expressions and validation logic for each field.
		// Any invalid regular expressions will be ignored.
		$listLogicFields = [];
		$listFormFields = \REDCap::getDataDictionary( 'array', false, true, $instrument );
		$listFieldNames = array_keys( $listFormFields );
		foreach ( $listFormFields as $fieldName => $infoField )
		{
			if ( in_array( $infoField[ 'field_type' ], [ 'text', 'notes' ] ) )
			{
				$annotation = str_replace( chr(1), '', $infoField[ 'field_annotation' ] );
				$annotation = str_replace( '$', chr(1), $annotation );
				$annotation = \Form::replaceIfActionTag( $annotation,
				                                         $this->getProjectId(), $record,
				                                         $eventID, $instrument, $instance );
				$annotation = str_replace( chr(1), '$', $annotation );
				$hasRegex = false;
				$fieldRegex = '';
				if ( $allowedRegex )
				{
					$hasRegex = preg_match( "/(^|\\s)@REGEX=((\'[^\'\r\n]*\')|" .
					                        "(\"[^\"\r\n]*\"))(\\s|$)/",
					                        $annotation, $regexMatches );
					$fieldRegex = substr( $regexMatches[ 2 ], 1, -1 );
					$validRegex = ( preg_match( $regexMatches[ 2 ], '' ) !== false );
					if ( ! $validRegex )
					{
						$hasRegex = false;
						$fieldRegex = '';
					}
				}
				$fieldLogic =
						\Form::getValueInParenthesesActionTag( $annotation, '@VALIDATE-LOGIC' );
				if ( $fieldLogic != '' )
				{
					$listFL = preg_split( '/([\'"])/', $fieldLogic, -1,
					                      PREG_SPLIT_DELIM_CAPTURE );
					$flQuote = '';
					$flField = '';
					$fieldLogic = '';
					foreach ( $listFL as $flPart )
					{
						if ( $flQuote == '' && ( $flPart == "'" || $flPart == '"' ) )
						{
							$flQuote = $strPart;
						}
						elseif ( $flQuote != '' && $flQuote == $flPart )
						{
							$flQuote = '';
						}
						elseif ( $flQuote == '' )
						{
							$listFL2 = preg_split( '/((?:\\[[A-Za-z0-9_-]+\\]){1,3})/',
							                       $flPart, -1, PREG_SPLIT_DELIM_CAPTURE );
							$flPart = '';
							foreach ( $listFL2 as $flPart2 )
							{
								if ( preg_match( '/((?:\\[[A-Za-z0-9_-]+\\]){1,3})/',
								     $flPart2 ) && ! in_array( substr( $flPart2, 1, -1 ),
								                               $listFieldNames ) )
								{
									$flPart2 =
										\REDCap::evaluateLogic( $flPart2, $this->getProjectId(),
										                        $record, $eventID, $instance,
										                        $instrument, $instrument, null,
										                        true, false );
									if ( strpos( $flPart2, "'" ) === false )
									{
										$flPart2 = "'" . $flPart2 . "'";
									}
									else
									{
										$flPart2 = '"' . $flPart2 . "'";
									}
								}
								$flPart .= $flPart2;
							}
						}
						$fieldLogic .= $flPart;
					}
					$fieldLogic = \LogicTester::formatLogicToJS( $fieldLogic, false, $eventID,
					                                             false, $this->getProjectId() );
				}
				$forceUppercase = preg_match( "/(^|\\s)@UPPERCASE(\\s|$)/", $annotation );
				$forceLowercase = ( ! $forceUppercase &&
				                    preg_match( "/(^|\\s)@LOWERCASE(\\s|$)/", $annotation ) );
				if ( $hasRegex || $fieldLogic != '' || $forceUppercase || $forceLowercase )
				{
					$message = \Form::getValueInQuotesActionTag( $annotation, '@VALIDATE-MESSAGE' );
					$listLogicFields[ $fieldName ] = [ 'regex' => $fieldRegex,
					                                   'logic' => $fieldLogic,
					                                   'lcase' => $forceLowercase,
					                                   'ucase' => $forceUppercase,
					                                   'type' => $infoField[ 'field_type' ],
					                                   'message' => $message ];
				}
			}
		}

		if ( count( $listLogicFields ) > 0 )
		{


			// Output JavaScript.
?>
<script type="text/javascript">
$(function()
{
  var vOldDatediff = datediff
  datediff = function ( d1, d2, unit, dateformat, returnSigned )
  {
    if ( dateformat == 'dmy' )
    {
      if ( d1.slice(2,3) == '-' )
      {
        d1 = d1.slice(6,10) + '-' + d1.slice(3,5) + '-' + d1.slice(0,2) + d1.slice(10)
      }
      if ( d2.slice(2,3) == '-' )
      {
        d2 = d2.slice(6,10) + '-' + d2.slice(3,5) + '-' + d2.slice(0,2) + d2.slice(10)
      }
      dateformat = 'ymd'
    }
    else if ( dateformat == 'mdy' )
    {
      if ( d1.slice(2,3) == '-' )
      {
        d1 = d1.slice(6,10) + '-' + d1.slice(0,5) +  d1.slice(10)
      }
      if ( d2.slice(2,3) == '-' )
      {
        d2 = d2.slice(6,10) + '-' + d2.slice(0,5) + d2.slice(10)
      }
      dateformat = 'ymd'
    }
    return vOldDatediff( d1, d2, unit, dateformat, returnSigned )
  }
  var vFuncGetValue = function ( vElem )
  {
    if ( typeof vElem.attributes.fv != 'undefined' )
    {
      if ( vElem.attributes.fv.value.indexOf('_dmy') != -1 )
      {
        return vElem.value.slice(6,10) + '-' + vElem.value.slice(3,5) + '-' +
               vElem.value.slice(0,2) + vElem.value.slice(10)
      }
      if ( vElem.attributes.fv.value.indexOf('_mdy') != -1 )
      {
        return vElem.value.slice(6,10) + '-' + vElem.value.slice(0,5) + vElem.value.slice(10)
      }
    }
    return vElem.value
  }
  var vFuncValidate = function ( vElem, vPattern, vLogic, vMessage )
  {
    var vRegex = new RegExp( vPattern )
    vLogic = vLogic.replace(/(document\.form\.[a-z_]+)\.value/,'vFuncGetValue($1)')
    var vLogicResult = vLogic == '' ? true
                                : (new Function('vFuncGetValue', 'return ' + vLogic))(vFuncGetValue)
    if ( vElem.value == '' || ( vLogicResult && ( vPattern == '' || vRegex.test( vElem.value ) ) ) )
    {
      vElem.style.fontWeight = 'normal'
      vElem.style.backgroundColor = '#FFFFFF'
      return true
    }
    var vPopupID = 'redcapValidationErrorPopup'
    var vPopupMsg = 'The value you provided could not be validated because it does not follow ' +
                    'the expected format. Please try again.'
    if ( vMessage != '' )
    {
      vPopupMsg = vMessage
    }
    $('#' + vPopupID).remove()
    initDialog( vPopupID )
    $('#' + vPopupID).html(vPopupMsg)
    setTimeout( function()
    {
      simpleDialog( vPopupMsg, null, vPopupID, null, function()
                    {
                      try
                      {
                        $('.ui-dialog .simpleDialog:not(#redcapValidationErrorPopup)').dialog('close')
                      } catch (ex) {}
                      vElem.focus()
                    } )
    }, 20 )
    vElem.style.fontWeight = 'bold'
    vElem.style.backgroundColor = '#FFB7BE'
    return false
  }
  var vFields = JSON.parse( $('<div></div>')
                .html('<?php echo addslashes( $this->escape( json_encode($listLogicFields) ) ); ?>')
                .text() )
  Object.keys( vFields ).forEach( function( vFieldName )
  {
    var vFieldData = vFields[ vFieldName ]
    if ( vFieldData.type == 'notes' )
    {
      var vFieldObj = $('textarea[name="' + vFieldName + '"]')
    }
    else
    {
      var vFieldObj = $('input[name="' + vFieldName + '"]')
    }
    if ( vFieldObj.length < 1 )
    {
      return
    }
    if ( vFieldData.regex != '' || vFieldData.logic != '' )
    {
      var vOrigValidate = function(){return true}
      if ( typeof vFieldObj[0].onblur == 'function' )
      {
        vOrigValidate = vFieldObj[0].onblur
      }
      vFieldObj[0].onblur = function()
      {
        if ( vFuncValidate( this, vFieldData.regex, vFieldData.logic, vFieldData.message ) )
        {
          vOrigValidate.call( this )
        }
      }
    }
    if ( vFieldData.ucase )
    {
      vFieldObj.on('change',function(){this.value = this.value.toUpperCase()})
      vFieldObj.on('keyup',function(){this.value = this.value.toUpperCase()})
      vFieldObj.on('blur',function(){this.value = this.value.toUpperCase()})
    }
    else if ( vFieldData.lcase )
    {
      vFieldObj.on('change',function(){this.value = this.value.toLowerCase()})
      vFieldObj.on('keyup',function(){this.value = this.value.toLowerCase()})
      vFieldObj.on('blur',function(){this.value = this.value.toLowerCase()})
    }
  })
})
</script>
<?php


		}
	}



	// Output JavaScript to provide a 'continue anyway' link on surveys when an error message
	// appears due to incomplete required fields.

	protected function outputSurveyValidationSkip( $instrument )
	{
		// Stop here if skip required fields validation not enabled.
		if ( ! $this->getProjectSetting( 'survey-skip-validate' ) )
		{
			return;
		}

		// Stop here if the survey is exempted from this feature.
		if ( $this->getProjectSetting( 'survey-skip-validate-exempt-forms' ) )
		{
			if ( in_array( $instrument,
			               $this->getProjectSetting( 'survey-skip-validate-exempt-form' ) ) )
			{
				return;
			}
		}


		// Output JavaScript.
		addLangToJS( [ 'data_entry_287',       // More save options
		               'survey_163',           // You have partially completed this survey
		               'data_entry_199',       // SAVE YOUR CHANGES?
		               'survey_1312',          // Return and Edit Response
		               'data_entry_212',       // Save & Mark Survey as Complete
		               'data_entry_536' ] );   // Next Page >>
?>
<script type="text/javascript">
$(function()
{
  var vLastPage = ($('button[name="submit-btn-saverecord"]').find('[data-rc-lang="data_entry_536"' +
                   '],[data-mlm="survey-survey_btn_text_next_page"]').length == 0)
  var vDialogCount = 0
  var vDialogTimer = setInterval( function()
  {
    var vDialogBottom = $('div[aria-describedby="reqPopup"] div.ui-dialog-buttonpane')
    if ( vDialogBottom.length > 0 )
    {
      clearInterval( vDialogTimer )
      var vContinueLink = $('<a href="#" style="color:#6d6d88">' + lang.data_entry_287 + '</a>')
      vContinueLink.on('click', function()
      {
        var vForm = $('#form')
        simpleDialog(lang.survey_163,
                     lang.data_entry_199, null, null,
                     function()
                     {
                       vDialogBottom.find('button').trigger('click')
                     },
                     lang.survey_1312,
                     function()
                     {
                       vForm.attr('action', vForm.attr('action') + '&__skipvalidate=1')
                       $('[name="submit-btn-saverecord"]').trigger('click')
                     },
                     ( vLastPage ? lang.data_entry_212 : lang.data_entry_536 ))
        if ( $('.ok-button').text().match(/^<i class="[^"]*"><\/i>$/) )
        {
          $('.ok-button').html($('.ok-button').text())
        }
        return false
      })
      var vContinueDiv = $('<div style="float:left;margin-top:10px;margin-left:5px"></div>')
      vContinueDiv.prepend( vContinueLink )
      vDialogBottom.prepend( vContinueDiv )
    }
    else if ( vDialogCount > 6 )
    {
      clearInterval( vDialogTimer )
    }
    vDialogCount++
  }, 300)
})
</script>
<?php

	}





	// Set the default values as required from the @DEFAULT-CALC and @RANDOMNUMBER action tags.

	function performDefaultValues( $instrument, $record, $eventID, $instance )
	{
		$hasDefaultCalc = $this->getSystemSetting( 'enable-default-calc' );
		$hasRandomnumber = $this->getSystemSetting( 'enable-randomnumber' );
		if ( ! $hasDefaultCalc && ! $hasRandomnumber )
		{
			return;
		}
		$listFieldNames = \REDCap::getFieldNames( $instrument );
		foreach ( $listFieldNames as $fieldName )
		{
			$annotation = $GLOBALS['Proj']->metadata[$fieldName]['misc'];
			$annotation = \Form::replaceIfActionTag( $annotation, $this->getProjectId(), $record,
			                                         $eventID, $instrument, $instance );
			$defaultCalc = $hasDefaultCalc
			               ? \Form::getValueInParenthesesActionTag( $annotation, '@DEFAULT-CALC' )
			               : '';
			if ( $defaultCalc != '' )
			{
				$defaultVal = \REDCap::evaluateLogic( $defaultCalc, $this->getProjectId(),
				                                      $record, $eventID, $instance,
				                                      $instrument, $instrument, null, true );
				$defaultVal = ( strpos( $defaultVal, "'" ) === false )
				              ? ( "'" . $defaultVal . "'" )
				              : ( '"' . str_replace( '"', '', $defaultVal ) . '"' );
				$GLOBALS['Proj']->metadata[$fieldName]['misc'] =
						"@DEFAULT=" . $defaultVal . " " . $annotation;
			}
			elseif ( $hasRandomnumber &&
			        preg_match( '/(^|\\s)@RANDOMNUMBER(\\(( *-?[0-9]+ *, *-?[0-9]+ *)\\))?(\\s|$)/',
			                    $annotation, $randomnumberMatches ) )
			{
				$randomnumber = 0;
				$randomnumberRange = $randomnumberMatches[3] ?? '';
				if ( $randomnumberRange == '' )
				{
					$randomnumber = random_int( 0, ( PHP_INT_MAX - 1 ) ) / PHP_INT_MAX;
					$decimalPlaces = -1;
					$validationType =
							$GLOBALS['Proj']->metadata[$fieldName]['element_validation_type'];
					if ( $validationType == 'integer' || $validationType == 'int' )
					{
						$decimalPlaces = 0;
					}
					elseif ( strpos( $validationType, 'number_' ) === 0 )
					{
						$decimalPlaces = intval( substr( $validationType, 7, 1 ) );
					}
					if ( $decimalPlaces > -1 )
					{
						$randomnumber = round( $randomnumber, $decimalPlaces );
					}
					if ( strpos( $validationType, '_comma_decimal' ) !== false )
					{
						$randomnumber = str_replace( '.', ',', $randomnumber );
					}
				}
				else
				{
					$randomnumberRange = explode( ',', $randomnumberRange );
					$randomnumberRange[0] = intval( $randomnumberRange[0] );
					$randomnumberRange[1] = intval( $randomnumberRange[1] );
					if ( $randomnumberRange[0] > $randomnumberRange[1] )
					{
						$randomnumberTemp = $randomnumberRange[1];
						$randomnumberRange[1] = $randomnumberRange[0];
						$randomnumberRange[0] = $randomnumberTemp;
					}
					$randomnumber = random_int( $randomnumberRange[0], $randomnumberRange[1] );
				}
				$GLOBALS['Proj']->metadata[$fieldName]['misc'] =
						"@DEFAULT='" . $randomnumber . "' " . $annotation;
			}
		}
	}





	// Enforce values validation for survey.

	function performSurveyValuesValidate( $instrument )
	{
		if ( ! $this->getProjectSetting( 'enforce-validation' ) )
		{
			return;
		}
		if ( $this->getProjectSetting( 'enforce-validation-exempt-forms' ) )
		{
			$listExemptForms = $this->getProjectSetting( 'enforce-validation-exempt-form' );
			$listExemptModes = $this->getProjectSetting( 'enforce-validation-exempt-mode' );
			for ( $i = 0; $i < count( $listExemptForms ); $i++ )
			{
				if ( $listExemptForms[ $i ] == $instrument &&
				     ( $listExemptModes[ $i ] == 'A' || $listExemptModes[ $i ] == 'V' ) )
				{
					return;
				}
			}
		}
		$listFieldNames = \REDCap::getFieldNames( $instrument );
		foreach ( $listFieldNames as $fieldName )
		{
			$annotation = $GLOBALS['Proj']->metadata[$fieldName]['misc'];
			$GLOBALS['Proj']->metadata[$fieldName]['misc'] =
						"@FORCE-MINMAX " . $annotation;
		}
	}





	// Output JavaScript to remove action tags from the action tags guide.

	function provideActionTagRemove( $listActionTags )
	{

?>
<script type="text/javascript">
$(function()
{
  var vListTagsRemove = <?php echo json_encode( $listActionTags ), "\n"; ?>
  var vActionTagPopup = actionTagExplainPopup
  actionTagExplainPopup = function(hideBtns)
  {
    vActionTagPopup(hideBtns)
    var vCheckTagsPopup = setInterval( function()
    {
      if ( $('div[aria-describedby="action_tag_explain_popup"]').length == 0 )
      {
        return
      }
      clearInterval( vCheckTagsPopup )
      var vActionTagTable = $('#action_tag_explain_popup table');
      var vRows = vActionTagTable.find('tr')
      for ( var i = 0; i < vRows.length; i++ )
      {
        var vTag = vRows.eq(i).find('td:eq(1)').text()
        if ( vListTagsRemove.includes( vTag ) )
        {
          vRows.eq(i).css('display','none')
        }
        if ( vTag == '@VALIDATE-MESSAGE' && vListTagsRemove.includes( '@REGEX' ) )
        {
          var vDescription = vRows.eq(i).find('td:eq(2)').html()
          vDescription = vDescription.replace('regular expression (@REGEX) or ','')
          vRows.eq(i).find('td:eq(2)').html( vDescription )
        }
      }
    }, 200 )
  }
})
</script>
<?php

	}





	// Module settings validation.

	public function validateSettings( $settings )
	{
		$errMsg = '';

		if ( $settings['enforce-validation'] && $settings['enforce-validation-exempt-forms'] )
		{
			$listExemptForms = [];
			for ( $i = 0; $i < count( $settings['enforce-validation-exempt'] ); $i++ )
			{
				if ( $settings['enforce-validation-exempt-form'][$i] == '' )
				{
					$errMsg .= "\n- Exempt form (from validation enforcement) " . ($i+1) .
					           " is missing.";
				}
				elseif ( in_array( $settings['enforce-validation-exempt-form'][$i],
				                   $listExemptForms ) )
				{
					$errMsg .= "\n- Exempt form (from validation enforcement) " . ($i+1) .
					           " is a duplicate.";
				}
				else
				{
					$listExemptForms[] = $settings['enforce-validation-exempt-form'][$i];
				}
				if ( $settings['enforce-validation-exempt-mode'][$i] == '' )
				{
					$errMsg .= "\n- Exemption mode (from validation enforcement) " . ($i+1) .
					           " is missing.";
				}
			}
		}

		if ( $settings['survey-skip-validate'] && $settings['survey-skip-validate-exempt-forms'] )
		{
			$listExemptForms = [];
			for ( $i = 0; $i < count( $settings['survey-skip-validate-exempt-form'] ); $i++ )
			{
				if ( $settings['survey-skip-validate-exempt-form'][$i] == '' )
				{
					$errMsg .= "\n- Exempt form (from survey continue) " . ($i+1) . " is missing.";
				}
				elseif ( in_array( $settings['survey-skip-validate-exempt-form'][$i],
				                   $listExemptForms ) )
				{
					$errMsg .= "\n- Exempt form (from survey continue) " . ($i+1) .
					           " is a duplicate.";
				}
				else
				{
					$listExemptForms[] = $settings['survey-skip-validate-exempt-form'][$i];
				}
			}
		}

		if ( $errMsg != '' )
		{
			return "Your configuration contains errors:$errMsg";
		}

		return null;
	}


}

