import { __ } from '@wordpress/i18n';
import { Card, CardBody } from '@wordpress/components';

const Header = ({ title, description, actions }) => {
  return (
    <Card className='atria-connector-card atria-connector-header'>
        <CardBody className='atria-connector-header-body'>
            <div>
                <p className='atria-connector-header-plugin'>
                    {__('Atria Connector', 'atria-connector')}
                </p>
                <h1 className='atria-connector-header-title'>{title}</h1>
                {description && (
                    <p className='atria-connector-header-description'>{description}</p>
                )}
            </div>
            {actions && <div className='atria-connector-header-actions'>{actions}</div>}
        </CardBody>
    </Card>
  );
};

export default Header;
